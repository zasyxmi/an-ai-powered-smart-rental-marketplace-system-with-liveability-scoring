<?php

namespace Database\Factories;

use App\Models\ListingReport;
use App\Models\Property;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ListingReport>
 */
class ListingReportFactory extends Factory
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
            'reporter_id' => null,
            'reporter_name' => fake()->name(),
            'reporter_email' => fake()->safeEmail(),
            'reason' => 'Misleading listing',
            'status' => 'pending',
            'description' => 'Mock moderation scenario for development, not a real complaint.',
            'ip_address' => '192.0.2.10',
        ];
    }
}
