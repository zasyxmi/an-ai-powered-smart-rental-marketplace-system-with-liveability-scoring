<?php

namespace Database\Factories;

use App\Models\Property;
use App\Models\PropertyView;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PropertyView>
 */
class PropertyViewFactory extends Factory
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
            'user_id' => null,
            'viewed_at' => now(),
            'session_id' => 'dev-'.fake()->uuid(),
            'ip_address' => '192.0.2.1',
            'user_agent' => 'SmartRental Development Fixture',
        ];
    }
}
