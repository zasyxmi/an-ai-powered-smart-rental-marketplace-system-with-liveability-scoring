<?php

namespace Database\Factories;

use App\Models\LandlordProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LandlordProfile>
 */
class LandlordProfileFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory()->landlord(),
            'company_name' => fake()->randomElement(['Faizal Student Homes (Demo)', 'Mei Ling Room Rentals (Demo)', 'Nair Urban Living (Demo)']),
            'bio' => 'Mock Malaysian landlord profile for development.',
            'contact_phone' => '0100000000',
        ];
    }
}
