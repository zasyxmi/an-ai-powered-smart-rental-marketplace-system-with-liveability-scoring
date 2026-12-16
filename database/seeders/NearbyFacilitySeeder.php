<?php

namespace Database\Seeders;

use App\Models\NearbyFacility;

class NearbyFacilitySeeder extends DevelopmentSeeder
{
    protected function seed(): void
    {
        $labels = ['transport' => 'Transit stop', 'hospital' => 'Community hospital', 'education' => 'Education centre', 'shopping' => 'Neighbourhood shops', 'safety' => 'Community police post'];
        foreach (self::listings() as $code => $listing) {
            $property = $this->property($code);
            foreach ($labels as $category => $label) {
                $index = array_search($category, array_keys($labels), true);
                $distance = 300 + $index * 350 + array_search($code, array_keys(self::listings()), true) * 40;
                $this->saveFixture(NearbyFacility::class, ['property_id' => $property->id, 'external_place_id' => 'mock:'.$code.':'.$category], [
                    'name' => '[MOCK] '.$listing['city'].' '.$label,
                    'category' => $category, 'address' => 'Illustrative nearby location in '.$listing['city'].'; not map-verified',
                    'latitude' => $listing['latitude'] + 0.001 * ($index + 1),
                    'longitude' => $listing['longitude'] + 0.001 * ($index + 1),
                    'distance_meters' => $distance, 'travel_time_minutes' => (int) ceil($distance / 80),
                    'source' => 'development_mock',
                ]);
            }
        }
    }
}
