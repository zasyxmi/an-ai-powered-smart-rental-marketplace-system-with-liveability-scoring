<?php

namespace Database\Factories;

use App\Models\Property;
use App\Models\PropertyRule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PropertyRule>
 */
class PropertyRuleFactory extends Factory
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
            'smoking_allowed' => false,
            'pets_allowed' => false,
            'visitors_allowed' => true,
            'cooking_allowed' => true,
            'minimum_stay_months' => 6,
            'additional_rules' => 'Quiet hours 10pm to 7am. Keep common areas clean.',
        ];
    }
}
