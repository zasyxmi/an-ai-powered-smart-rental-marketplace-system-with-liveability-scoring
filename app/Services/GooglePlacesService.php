<?php

namespace App\Services;

use App\Models\Property;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class GooglePlacesService
{
    public function __construct(private DistanceCalculationService $distances, private TransportationFacilityService $transportation) {}

    public const ENDPOINT = 'https://places.googleapis.com/v1/places:searchNearby';

    public const FIELD_MASK = 'places.id,places.displayName,places.formattedAddress,places.location,places.types';

    /**
     * Response content lives only in this request, never in a session or cache.
     *
     * @param  list<string>|null  $selectedCategories
     * @return array<string, array{status: string, error: ?string, places: list<array{id: string, name: string, address: string, latitude: ?float, longitude: ?float, attributions?: list<array{provider: string, uri: ?string}>}>}>
     */
    public function searchNearby(Property $property, ?array $selectedCategories = null, array $transportation = []): array
    {
        Validator::make(Arr::only($property->getAttributes(), ['latitude', 'longitude']), [
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
        ], ['required' => 'Save valid property coordinates before detecting facilities.',
            'numeric' => 'Save valid property coordinates before detecting facilities.',
            'between' => 'Save valid property coordinates before detecting facilities.'])->validate();

        $key = config('google-maps.server_key');
        if (! is_string($key) || trim($key) === '') {
            throw ValidationException::withMessages(['facilities' => 'Nearby detection is unavailable. Configure the server-side Google Maps key.']);
        }

        $categories = config('google-maps.nearby.categories');
        if ($selectedCategories !== null) {
            $exploration = config('google-maps.exploration.categories', []);
            Validator::make(['categories' => $selectedCategories], [
                'categories' => ['required', 'array', 'list', 'min:1', 'max:9'],
                'categories.*' => ['required', 'string', 'distinct', Rule::in(array_keys($exploration))],
            ])->validate();
            $categories = [];
            foreach ($selectedCategories as $category) {
                if ($category === 'transportation') {
                    $categories += $this->transportation->searches($transportation);
                } else {
                    $categories[$category] = $exploration[$category]['types'];
                }
            }
        }
        $radius = config('google-maps.nearby.radius');
        $limit = config('google-maps.nearby.max_results');
        if (! is_array($categories) || $categories === [] || ! is_numeric($radius) || $radius <= 0 || $radius > 50000
            || ! is_int($limit) || $limit < 1 || $limit > 10) {
            throw ValidationException::withMessages(['facilities' => 'Nearby detection configuration is invalid.']);
        }
        foreach ($categories as $category => $types) {
            if (! is_string($category) || ! is_array($types) || $types === [] || ! array_is_list($types)
                || count($types) > 50 || count(array_filter($types, is_string(...))) !== count($types)) {
                throw ValidationException::withMessages(['facilities' => 'Nearby detection configuration is invalid.']);
            }
        }

        $fieldMask = self::FIELD_MASK.($selectedCategories !== null ? ',places.attributions' : '');
        $requestedAt = CarbonImmutable::now('UTC');
        $responses = Http::pool(function (Pool $pool) use ($categories, $radius, $limit, $property, $key, $fieldMask): array {
            $requests = [];
            foreach ($categories as $category => $types) {
                $mask = $fieldMask;
                if (str_starts_with($category, 'transport:')) {
                    $mask .= ',places.primaryType';
                    if (array_intersect($types, ['light_rail_station', 'subway_station', 'train_station'])) {
                        $mask .= ',places.transitStation.agencies.lines.vehicleType';
                    }
                }
                $requests[] = $pool->as($category)->asJson()->acceptJson()
                    ->withHeaders(['X-Goog-Api-Key' => $key, 'X-Goog-FieldMask' => $mask])
                    ->withOptions(['allow_redirects' => false])->connectTimeout(3)->timeout(8)
                    ->post(self::ENDPOINT, [
                        'includedTypes' => $types,
                        'maxResultCount' => $limit,
                        'rankPreference' => 'DISTANCE',
                        'languageCode' => 'en',
                        'regionCode' => 'MY',
                        'locationRestriction' => ['circle' => [
                            'center' => ['latitude' => (float) $property->latitude, 'longitude' => (float) $property->longitude],
                            'radius' => (float) $radius,
                        ]],
                    ]);
            }

            return $requests;
        });

        $results = [];
        foreach ($categories as $category => $types) {
            $response = $responses[$category] ?? null;
            $classification = null;
            try {
                if (! $response instanceof Response) {
                    $results[$category] = $this->failure($category, 'Network connection failed or timed out. Try again later.');
                } elseif (! $response->successful()) {
                    $message = match ($response->status()) {
                        400 => 'Google rejected the request. Check the search configuration.',
                        401, 403 => 'Google denied access. Check API permissions, billing and key restrictions.',
                        429 => 'Google quota exceeded. Try again later.',
                        default => 'Google Places is unavailable. Try again later.',
                    };
                    $results[$category] = $this->failure($category, $message, $response->status());
                } else {
                    $data = $response->json();
                    $places = is_array($data) ? (array_key_exists('places', $data) ? $data['places'] : []) : null;
                    $classification = isset($data['error']) ? 'provider_rejection' : null;
                    if (! is_array($data) || isset($data['error']) || ! is_array($places) || ! array_is_list($places)
                        || Validator::make(['places' => $places], [
                            'places.*' => ['array'],
                            'places.*.id' => ['required', 'string', 'max:255'],
                            'places.*.displayName.text' => ['sometimes', 'string'],
                            'places.*.formattedAddress' => ['sometimes', 'string'],
                            'places.*.types' => ['required', 'array'],
                            'places.*.types.*' => ['string'],
                            'places.*.primaryType' => ['sometimes', 'string'],
                        ])->fails()) {
                        $results[$category] = $this->failure($category, 'Google returned an invalid response. Try again later.');

                        continue;
                    }
                    $normalized = [];
                    foreach ($places as $place) {
                        if (! array_intersect($types, $place['types'])) {
                            $results[$category] = $this->failure($category, 'Google returned an unexpected facility type. Try again later.');

                            continue 2;
                        }
                        $location = is_array($place['location'] ?? null) ? $place['location'] : [];
                        $hasCoordinates = $this->distances->validCoordinates($location['latitude'] ?? null, $location['longitude'] ?? null);
                        $normalized[$place['id']] = ['id' => $place['id'], 'name' => $place['displayName']['text'] ?? 'Name unavailable',
                            'address' => $place['formattedAddress'] ?? 'Address unavailable',
                            'latitude' => $hasCoordinates ? (float) $location['latitude'] : null,
                            'longitude' => $hasCoordinates ? (float) $location['longitude'] : null];
                        if ($selectedCategories !== null) {
                            if (str_starts_with($category, 'transport:')) {
                                $normalized[$place['id']]['types'] = $place['types'];
                                $normalized[$place['id']]['primary_type'] = is_string($place['primaryType'] ?? null) ? $place['primaryType'] : null;
                                $normalized[$place['id']]['vehicle_types'] = [];
                                $agencies = data_get($place, 'transitStation.agencies', []);
                                foreach (is_array($agencies) ? $agencies : [] as $agency) {
                                    $lines = is_array($agency) ? ($agency['lines'] ?? []) : [];
                                    foreach (is_array($lines) ? $lines : [] as $line) {
                                        if (is_array($line) && is_string($line['vehicleType'] ?? null)) {
                                            $normalized[$place['id']]['vehicle_types'][] = $line['vehicleType'];
                                        }
                                    }
                                }
                            }
                            $attributions = is_array($place['attributions'] ?? null) ? $place['attributions'] : [];
                            $normalized[$place['id']]['attributions'] = array_values(array_filter(array_map(function (mixed $attribution): ?array {
                                if (! is_array($attribution) || ! is_string($attribution['provider'] ?? null)) {
                                    return null;
                                }
                                $uri = $attribution['providerUri'] ?? null;
                                $safeUri = is_string($uri) && preg_match('~^https?://~i', $uri) && filter_var($uri, FILTER_VALIDATE_URL);

                                return ['provider' => $attribution['provider'], 'uri' => $safeUri ? $uri : null];
                            }, $attributions)));
                        }
                    }
                    $results[$category] = ['status' => 'success', 'error' => null, 'places' => array_slice(array_values($normalized), 0, $limit)];
                }
            } finally {
                $status = $response instanceof Response ? $response->status() : null;
                $seconds = $response instanceof Response ? ($response->handlerStats()['total_time'] ?? null) : null;
                $outcome = $response instanceof ConnectionException
                    ? ApiUsageAttempt::connectionOutcome($response)
                    : ApiUsageRecorder::classify($status, ($results[$category]['status'] ?? null) === 'success', $classification);
                ApiUsageRecorder::record('nearby_search', $outcome, $requestedAt, $status,
                    is_numeric($seconds) && $seconds > 0 ? (int) round($seconds * 1000) : null);
            }
        }

        return $results;
    }

    /** @return array{status: string, error: string, places: array} */
    private function failure(string $category, string $message, ?int $status = null): array
    {
        Log::warning('Nearby facility category search failed.', ['category' => $category, 'status' => $status]);

        return ['status' => 'failed', 'error' => $message, 'places' => []];
    }
}
