<?php

namespace Database\Factories;

use App\Models\LiveabilityScore;
use App\Models\Property;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LiveabilityScore>
 */
class LiveabilityScoreFactory extends Factory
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
            'overall_score' => '79.40',
            'transport_score' => '80.00',
            'healthcare_score' => '75.00',
            'education_score' => '85.00',
            'shopping_score' => '78.00',
            'safety_score' => '78.00',
            'category_scores' => ['transport' => 80, 'hospital' => 75, 'education' => 85, 'shopping' => 78, 'safety' => 78],
            'calculation_details' => ['mock' => true, 'weights_percent' => ['transport' => 30, 'hospital' => 20, 'education' => 20, 'shopping' => 15, 'safety' => 15]],
            'calculation_version' => 'development-mock-v1',
            'calculated_at' => now(),
        ];
    }
}
