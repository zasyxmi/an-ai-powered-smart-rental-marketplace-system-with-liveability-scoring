<?php

namespace Database\Factories;

use App\Models\Property;
use App\Models\RentalApplication;
use App\Models\TenantProfile;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RentalApplication>
 */
class RentalApplicationFactory extends Factory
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
            'tenant_profile_id' => TenantProfile::factory(),
            'move_in_date' => '2026-11-01',
            'duration_months' => 12,
            'preferences' => [],
            'status' => 'pending',
        ];
    }

    public function approved(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => 'approved',
            'reviewed_at' => now(),
        ]);
    }

    public function rejected(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => 'rejected', 'reviewed_at' => now(),
            'rejection_reason' => 'Development scenario: incompatible move-in date.',
        ]);
    }

    public function cancelled(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => 'cancelled', 'cancelled_at' => now(),
        ]);
    }
}
