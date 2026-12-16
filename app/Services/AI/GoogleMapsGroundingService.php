<?php

namespace App\Services\AI;

use App\Exceptions\GroundingException;
use App\Models\User;
use App\Services\ApiUsageAttempt;
use App\Services\ApiUsageRecorder;
use App\Services\DistanceCalculationService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use JsonException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class GoogleMapsGroundingService
{
    public function __construct(private PropertyRetrievalService $properties, private DistanceCalculationService $distances) {}

    public function search(int $propertyId, string $category, ?User $actor = null): GroundingContext
    {
        $settings = $this->settings();
        $queries = config('google-maps-grounding.categories', []);
        if (! is_array($queries) || ! isset($queries[$category]) || ! is_string($queries[$category]) || strlen($queries[$category]) > 200) {
            throw new GroundingException('unsupported_category', 'Choose a supported grounding facility category.');
        }
        try {
            $origin = $this->properties->locationForGrounding($propertyId, $actor);
        } catch (ModelNotFoundException) {
            throw new GroundingException('property_unavailable', 'Property not found or unavailable for public grounding.');
        } catch (HttpException) {
            throw new GroundingException('unauthorized', 'This access context is not authorized for public grounding.');
        }
        if (! $this->distances->validCoordinates($origin['latitude'], $origin['longitude'])) {
            throw new GroundingException('invalid_coordinates', 'Save valid property coordinates before using grounding.');
        }
        $key = config('google-maps-grounding.api_key');
        if (! is_string($key) || trim($key) === '') {
            throw new GroundingException('missing_api_key', 'Configure the separate server-side GOOGLE_MAPS_GROUNDING_API_KEY.');
        }
        if (strlen($key) > 1024 || preg_match('/[\s\x00-\x1F\x7F]/', $key)) {
            throw new GroundingException('invalid_configuration', 'The grounding credential configuration is invalid.');
        }

        return ApiUsageRecorder::observe('grounded_search', function (ApiUsageAttempt $attempt) use ($key, $settings, $queries, $category, $origin, $propertyId): GroundingContext {
            $started = hrtime(true);
            try {
                $response = $attempt->send(fn () => Http::asJson()->acceptJson()->withHeaders(['X-Goog-Api-Key' => $key])
                    ->connectTimeout(min(5, $settings['timeout']))->timeout($settings['timeout'])
                    ->withOptions(['allow_redirects' => false, 'verify' => true])
                    ->post($settings['base_url'].':searchText', [
                        'textQuery' => $queries[$category], 'languageCode' => $settings['language'], 'regionCode' => $settings['region'],
                        'pageSize' => $settings['max_results'], 'includeExtendedDetails' => false,
                        'locationBias' => ['circle' => ['center' => ['latitude' => (float) $origin['latitude'], 'longitude' => (float) $origin['longitude']], 'radiusMeters' => $settings['radius_meters']]],
                    ]));
            } catch (ConnectionException $exception) {
                $timeout = str_contains($exception->getMessage(), 'cURL error 28') || str_contains(strtolower($exception->getMessage()), 'timed out');
                throw new GroundingException($timeout ? 'timeout' : 'connection_failure', $timeout ? 'The Google grounding request timed out. No retry was made.' : 'Google grounding could not be reached. No retry was made.', requestMade: true);
            }
            $duration = (int) round((hrtime(true) - $started) / 1_000_000);
            try {
                if (! $response->successful()) {
                    $this->providerFailure($response->status(), $response->body());
                }
                if (strlen($response->body()) > 1_000_000) {
                    throw new GroundingException('unexpected_response', 'The grounding response exceeded the supported size.');
                }
                try {
                    $object = json_decode($response->body(), false, 64, JSON_THROW_ON_ERROR);
                    $data = json_decode($response->body(), true, 64, JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    throw new GroundingException('invalid_json', 'Google grounding returned invalid JSON.');
                }
                $attempt->responseIssue = (isset($data['error'])) ? 'provider_rejection' : null;
                if (! $object instanceof \stdClass || (array_diff(array_keys($data), ['summary', 'places', 'contentToken']) !== [])) {
                    throw new GroundingException('unexpected_response', 'Google grounding returned an unexpected response structure.');
                }

                $context = $this->parse($data, $propertyId, $category, $duration, $settings['max_results']);
                if ($context->diagnostic()['status'] === 'partial') {
                    $attempt->responseIssue = 'partial_response';
                }

                return $context;
            } catch (GroundingException $exception) {
                throw new GroundingException($exception->classification, $exception->getMessage(), $exception->httpStatus, requestMade: true);
            }
        });
    }

    /** @return array{base_url: string, timeout: int, max_results: int, radius_meters: float, language: string, region: string} */
    private function settings(): array
    {
        $enabled = config('google-maps-grounding.enabled');
        if ($enabled === false) {
            throw new GroundingException('disabled', 'Google Maps grounding is disabled.');
        }
        $base = config('google-maps-grounding.base_url');
        $timeout = filter_var(config('google-maps-grounding.timeout'), FILTER_VALIDATE_INT);
        $limit = filter_var(config('google-maps-grounding.max_results'), FILTER_VALIDATE_INT);
        $radius = config('google-maps-grounding.radius_meters');
        $language = config('google-maps-grounding.language');
        $region = config('google-maps-grounding.region');
        if ($enabled !== true || ! is_string($base) || rtrim($base, '/') !== 'https://mapstools.googleapis.com/v1'
            || $timeout === false || $timeout < 1 || $timeout > 60 || $limit === false || $limit < 1 || $limit > 5
            || ! is_numeric($radius) || ! is_finite((float) $radius) || $radius <= 0 || $radius > 50000
            || ! in_array($language, config('google-maps-grounding.supported_languages', []), true)
            || ! is_string($region) || preg_match('/\A[A-Z]{2}\z/', $region) !== 1) {
            throw new GroundingException('invalid_configuration', 'Grounding requires the approved HTTPS endpoint, timeout 1-60 seconds, 1-5 results, radius up to 50000 metres, and supported language/region codes.');
        }

        return ['base_url' => rtrim($base, '/'), 'timeout' => $timeout, 'max_results' => $limit, 'radius_meters' => (float) $radius, 'language' => $language, 'region' => $region];
    }

    private function providerFailure(int $status, #[\SensitiveParameter] string $body): never
    {
        $data = json_decode($body, true);
        $reason = null;
        $details = is_array($data) ? ($data['error']['details'] ?? []) : [];
        if (is_array($details)) {
            foreach ($details as $detail) {
                if (is_array($detail) && ($detail['@type'] ?? '') === 'type.googleapis.com/google.rpc.ErrorInfo' && is_string($detail['reason'] ?? null)) {
                    $reason = $detail['reason'];
                    break;
                }
            }
        }
        [$classification, $message] = match (true) {
            $reason === 'SERVICE_DISABLED' => ['api_not_enabled', 'Enable Maps Experience agent tools for the Google Cloud project.'],
            in_array($reason, ['BILLING_DISABLED', 'BILLING_NOT_ACTIVE', 'BILLING_ACCOUNT_DISABLED', 'BILLING_NOT_ENABLED'], true) || $status === 402 => ['billing_failure', 'Check billing for the Google grounding project.'],
            $reason === 'API_KEY_INVALID' || $status === 401 => ['authentication_failure', 'Google grounding rejected the configured credentials.'],
            in_array($reason, ['API_KEY_SERVICE_BLOCKED', 'API_KEY_IP_ADDRESS_BLOCKED', 'API_KEY_HTTP_REFERRER_BLOCKED', 'API_KEY_ANDROID_APP_BLOCKED', 'API_KEY_IOS_APP_BLOCKED'], true) => ['api_key_restricted', 'The grounding API key restrictions denied this request.'],
            $status === 429 || in_array($reason, ['RATE_LIMIT_EXCEEDED', 'QUOTA_EXCEEDED'], true) => ['quota_exceeded', 'Google grounding quota or rate limit was exceeded.'],
            in_array($status, [400, 422], true) => ['invalid_request', 'Google grounding rejected the request parameters.'],
            $status === 403 => ['permission_failure', 'Google grounding denied access. Check API enablement, restrictions and billing.'],
            in_array($status, [408, 504], true) => ['timeout', 'Google grounding timed out.'],
            $status >= 500 => ['provider_error', 'Google grounding is temporarily unavailable.'],
            default => ['unexpected_http_status', 'Google grounding returned an unexpected HTTP status.'],
        };
        throw new GroundingException($classification, $message, $status);
    }

    /** @param array<string, mixed> $data */
    private function parse(#[\SensitiveParameter] array $data, int $propertyId, string $category, int $duration, int $limit): GroundingContext
    {
        $summary = $data['summary'] ?? null;
        $places = $data['places'] ?? [];
        $token = $data['contentToken'] ?? null;
        if (($summary !== null && ! is_string($summary)) || ($token !== null && ! is_string($token)) || ! is_array($places) || ! array_is_list($places) || count($places) > $limit) {
            throw new GroundingException('unexpected_response', 'Google grounding returned invalid summary or place records.');
        }
        $hasSummary = is_string($summary) && trim($summary) !== '';
        $issues = [];
        $validLinks = 0;
        $normalized = [];
        foreach ($places as $index => $place) {
            if (! is_array($place)) {
                throw new GroundingException('unexpected_response', 'Google grounding returned an invalid place record.');
            }
            foreach (['place', 'id'] as $field) {
                if (isset($place[$field]) && ! is_string($place[$field])) {
                    throw new GroundingException('unexpected_response', 'Google grounding returned an invalid place identifier.');
                }
            }
            $links = $place['googleMapsLinks'] ?? [];
            $attribution = $place['attribution'] ?? null;
            $location = $place['location'] ?? null;
            if (! is_array($links) || ($attribution !== null && ! is_array($attribution)) || ($location !== null && ! is_array($location))) {
                throw new GroundingException('unexpected_response', 'Google grounding returned invalid source metadata.');
            }
            $links = array_intersect_key($links, array_flip(['directionsUrl', 'placeUrl', 'writeAReviewUrl', 'reviewsUrl', 'photosUrl']));
            foreach ($links as $link) {
                if (! is_string($link)) {
                    throw new GroundingException('unexpected_response', 'Google grounding returned an invalid source link.');
                }
            }
            $sourceValid = $this->mapsLink($links['placeUrl'] ?? null);
            $validLinks += $sourceValid ? 1 : 0;
            if (! $sourceValid) {
                $issues[] = 'missing_or_invalid_source_links';
            }
            if (! is_array($attribution) || ! is_string($attribution['title'] ?? null) || ! is_string($attribution['url'] ?? null) || ! $this->httpsLink($attribution['url'])) {
                $issues[] = 'missing_or_invalid_attribution';
            }
            if ($location !== null && ! $this->distances->validCoordinates($location['latitude'] ?? null, $location['longitude'] ?? null)) {
                $issues[] = 'invalid_place_location';
            }
            $normalized[] = [
                'place' => $place['place'] ?? null, 'id' => $place['id'] ?? null, 'googleMapsLinks' => $links,
                'attribution' => is_array($attribution) ? array_intersect_key($attribution, array_flip(['title', 'url'])) : null,
                'location' => is_array($location) ? array_intersect_key($location, array_flip(['latitude', 'longitude'])) : null,
            ];
        }
        $citations = [];
        preg_match_all('/\[(\d+)\]/', $summary ?? '', $matches);
        foreach (array_unique($matches[1]) as $reference) {
            $index = (int) $reference;
            $resolved = array_key_exists($index, $normalized) && $this->mapsLink($normalized[$index]['googleMapsLinks']['placeUrl'] ?? null);
            if (! $resolved) {
                $issues[] = 'unresolved_citation';
            }
            $citations[] = ['marker' => '['.$reference.']', 'place_index' => $index, 'resolved' => $resolved];
        }
        if (! $hasSummary && $places !== []) {
            $issues[] = 'missing_summary';
        }
        if ($hasSummary && $places === []) {
            $issues[] = 'missing_associated_sources';
        }
        $issues = array_values(array_unique($issues));
        $status = ! $hasSummary && $places === [] ? 'no_results' : ($issues === [] ? 'available' : 'partial');
        $diagnostic = ['provider' => 'google_maps_experience_agent_tools', 'property_id' => $propertyId, 'category' => $category,
            'status' => $status, 'summary_received' => $hasSummary, 'place_count' => count($normalized), 'valid_source_link_count' => $validLinks,
            'duration_ms' => $duration, 'issues' => $issues, 'deepseek_request_made' => false];

        return new GroundingContext([
            'provider' => 'google_maps_experience_agent_tools', 'summary' => $summary, 'places' => $normalized,
            'contentToken' => $token, 'citations' => $citations, 'status' => $status, 'issues' => $issues,
            'llm_export_eligible' => false, 'retention' => 'request_only', 'radius_is_hard_restriction' => false, 'exhaustive_results' => false,
        ], $diagnostic);
    }

    private function httpsLink(mixed $url): bool
    {
        if (! is_string($url) || strlen($url) > 4096 || preg_match('/[\x00-\x20\x7F]/', $url) || ! filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }
        $parts = parse_url($url);

        return ($parts['scheme'] ?? '') === 'https' && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['port']);
    }

    private function mapsLink(mixed $url): bool
    {
        return $this->httpsLink($url) && in_array(strtolower(parse_url($url, PHP_URL_HOST)), ['maps.google.com', 'www.google.com', 'google.com', 'maps.app.goo.gl', 'www.google.com.my', 'maps.google.com.my'], true);
    }
}
