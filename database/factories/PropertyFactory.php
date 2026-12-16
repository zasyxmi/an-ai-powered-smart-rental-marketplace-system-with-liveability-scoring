<?php

namespace Database\Factories;

use App\Models\LandlordProfile;
use App\Models\Property;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Property>
 */
class PropertyFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'landlord_profile_id' => LandlordProfile::factory(),
            'title' => 'Furnished development room in '.fake()->randomElement(['Seksyen 7', 'SS15', 'SS2', 'Wangsa Maju']),
            'description' => 'Mock development listing. Address and coordinates are illustrative, not verified through Google Maps.',
            'property_type' => 'room',
            'address' => 'Unit '.fake()->numberBetween(1, 30).', Jalan Kristal 7/70, Seksyen 7',
            'city' => 'Shah Alam',
            'state' => 'Selangor',
            'monthly_rent' => '800.00',
            'platform_fee' => '24.00',
            'deposit_amount' => '800.00',
            'postcode' => '40000',
            'latitude' => '3.0724000',
            'longitude' => '101.4884000',
            'furnishing' => 'fully_furnished',
            'occupied_slots' => 0,
            'reserved_slots' => 0,
            'amenities' => ['wifi'],
            'total_slots' => 1,
        ];
    }
}
