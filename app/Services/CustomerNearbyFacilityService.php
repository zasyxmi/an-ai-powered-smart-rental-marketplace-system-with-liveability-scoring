<?php

namespace App\Services;

use App\Models\Property;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

class CustomerNearbyFacilityService
{
    public function __construct(private GooglePlacesService $places, private DistanceCalculationService $distances, private TransportationFacilityService $transport) {}

    /**
     * Exploration never writes property, facility or score records.
     *
     * @param  list<string>  $categories
     * @return array<string, array{status: string, error: ?string, places: list<array<string, mixed>>}>
     */
    public function detect(User $user, Property $property, array $categories): array
    {
        $lock = Cache::lock('customer-nearby:'.$user->id, 60);
        abort_unless($lock->get(), 409, 'A facility search is already running.');
        try {
            $cooldown = 'customer-nearby-cooldown:'.$user->id;
            abort_if(RateLimiter::tooManyAttempts($cooldown, 1), 429, 'Wait ten seconds before searching again.');
            $transportation = in_array('transportation', $categories, true)
                ? array_keys(config('google-maps.exploration.transportation', [])) : [];
            $transportSearches = $transportation !== [] ? $this->transport->searches($transportation) : [];
            $this->reserveBudget(count(array_diff($categories, ['transportation'])) + count($transportSearches));
            RateLimiter::hit($cooldown, 10);
            $results = $this->places->searchNearby($property, $categories, $transportation);
            foreach ($results as $category => $result) {
                foreach ($result['places'] as $index => $place) {
                    $results[$category]['places'][$index]['distance_meters'] = $this->distances->calculate(
                        $property->latitude, $property->longitude, $place['latitude'], $place['longitude']);
                }
                usort($results[$category]['places'], fn (array $first, array $second): int => ($first['distance_meters'] ?? INF) <=> ($second['distance_meters'] ?? INF) ?: strcmp($first['id'], $second['id']));
            }

            if ($transportSearches !== []) {
                $results['transportation'] = $this->transport->group($results, $transportation);
                $results = array_diff_key($results, $transportSearches);
                $results = array_replace(array_fill_keys($categories, null), $results);
            }

            return $results;
        } finally {
            $lock->release();
        }
    }

    private function reserveBudget(int $calls): void
    {
        $lock = Cache::lock('customer-nearby-budget', 10);
        abort_unless($lock->get(), 429, 'Facility searches are busy. Try again shortly.');
        try {
            $windows = ['minute' => [60, (int) config('google-maps.exploration.calls_per_minute')],
                'day' => [86400, (int) config('google-maps.exploration.calls_per_day')]];
            foreach ($windows as $window => [$seconds, $limit]) {
                abort_if(RateLimiter::attempts('customer-nearby-budget:'.$window) + $calls > $limit,
                    429, 'The application facility search limit has been reached. Try again later.');
            }
            foreach ($windows as $window => [$seconds, $limit]) {
                RateLimiter::increment('customer-nearby-budget:'.$window, $seconds, $calls);
            }
        } finally {
            $lock->release();
        }
    }
}
