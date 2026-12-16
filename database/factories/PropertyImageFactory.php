<?php

namespace Database\Factories;

use App\Models\Property;
use App\Models\PropertyImage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PropertyImage>
 */
class PropertyImageFactory extends Factory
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
            'image_path' => 'images/development/'.fake()->randomElement(['room', 'living', 'exterior']).'.svg',
            'caption' => 'Development placeholder, not a property photograph',
            'is_cover' => false,
            'sort_order' => 0,
        ];
    }
}
