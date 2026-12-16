<?php

namespace App\Services;

use App\Models\NearbyFacility;
use App\Models\Property;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class NearbyFacilityDetectionService
{
    public function __construct(private GooglePlacesService $places, private DistanceCalculationService $distances, private LiveabilityScoreService $scores) {}

    /** @return array<string, array{status: string, error: ?string, places: list<array{id: string, name: string, address: string, latitude: ?float, longitude: ?float, distance_meters: ?float}>}> */
    public function detect(User $actor, Property $property): array
    {
        Gate::forUser($actor)->authorize('update', $property);
        $lock = Cache::lock('nearby-detection:'.$property->id, 60);
        abort_unless($lock->get(), 409, 'Facility detection is already running.');

        try {
            $cooldown = 'nearby-cooldown:'.$property->id;
            abort_if(RateLimiter::tooManyAttempts($cooldown, 1), 429, 'Wait one minute before detecting facilities again.');
            RateLimiter::hit($cooldown, 60);
            $coordinates = $property->only(['latitude', 'longitude']);
            $results = $this->places->searchNearby($property);
            foreach ($results as $category => $result) {
                foreach ($result['places'] as $index => $place) {
                    $results[$category]['places'][$index]['distance_meters'] = $this->distances->calculate(
                        $coordinates['latitude'], $coordinates['longitude'], $place['latitude'], $place['longitude']);
                }
            }

            DB::transaction(function () use ($actor, $property, $coordinates, $results): void {
                $fresh = Property::whereKey($property->id)->lockForUpdate()->firstOrFail();
                Gate::forUser($actor->fresh())->authorize('update', $fresh);
                if ($fresh->only(['latitude', 'longitude']) !== $coordinates) {
                    throw ValidationException::withMessages(['facilities' => 'Property coordinates changed during detection. Please try again.']);
                }

                foreach ($results as $category => $result) {
                    if ($result['status'] !== 'success') {
                        continue;
                    }
                    $ids = array_column($result['places'], 'id');
                    $fresh->nearbyFacilities()->where('category', $category)->whereNotNull('google_place_id')
                        ->whereNotIn('google_place_id', $ids)->delete();
                    foreach ($result['places'] as $place) {
                        $id = $place['id'];
                        $facility = $fresh->nearbyFacilities()->where('category', $category)->where('google_place_id', $id)->first() ?? new NearbyFacility;
                        $facility->distance_meters = $place['distance_meters'];
                        $facility->forceFill(['property_id' => $fresh->id, 'category' => $category, 'google_place_id' => $id])->save();
                    }
                }
                $this->scores->saveForProperty($fresh, $results, (float) config('google-maps.nearby.radius'));
            });

            return $results;
        } finally {
            $lock->release();
        }
    }
}
