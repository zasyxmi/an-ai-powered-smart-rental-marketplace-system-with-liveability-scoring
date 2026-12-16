<?php

namespace Database\Factories;

use App\Models\Rental;
use App\Models\RentalApplication;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Rental>
 */
class RentalFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'rental_application_id' => RentalApplication::factory()->approved(),
            'start_date' => '2026-11-01',
            'end_date' => '2027-10-31',
            'monthly_rent' => fn (array $attributes): string => RentalApplication::findOrFail($attributes['rental_application_id'])->property->monthly_rent,
            'deposit_amount' => fn (array $attributes): string => RentalApplication::findOrFail($attributes['rental_application_id'])->property->deposit_amount,
            'service_fee' => fn (array $attributes): string => RentalApplication::findOrFail($attributes['rental_application_id'])->property->platform_fee,
            'currency' => 'MYR',
            'status' => 'pending_payment',
            'occupied_slots' => 0,
        ];
    }
}
