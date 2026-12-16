<?php

namespace Database\Factories;

use App\Models\NearbyFacility;
use App\Models\Property;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<NearbyFacility>
 */
class NearbyFacilityFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'property_id' => Property::factory(),
            'name' => '[MOCK] Shah Alam transit stop',
            'category' => 'transport',
            'distance_meters' => '500.00',
            'latitude' => '3.0738000',
            'longitude' => '101.5183000',
            'source' => 'development_mock',
        ];
    }
}
