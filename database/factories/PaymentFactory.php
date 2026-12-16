<?php

namespace Database\Factories;

use App\Models\Payment;
use App\Models\Rental;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Payment>
 */
class PaymentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'rental_id' => Rental::factory(),
            'user_id' => fn (array $attributes): int => Rental::findOrFail($attributes['rental_id'])->rentalApplication->tenantProfile->user_id,
            'payment_reference' => 'PAY-'.fake()->unique()->uuid(),
            'payment_type' => 'initial',
            'amount' => fn (array $attributes): float => (float) Rental::findOrFail($attributes['rental_id'])->monthly_rent + (float) Rental::findOrFail($attributes['rental_id'])->deposit_amount,
            'service_fee' => fn (array $attributes): string => Rental::findOrFail($attributes['rental_id'])->service_fee,
            'total_amount' => fn (array $attributes): float => round((float) $attributes['amount'] + (float) $attributes['service_fee'], 2),
            'currency' => 'MYR',
            'status' => 'pending',
            'gateway' => 'development_mock',
            'gateway_response' => ['mock' => true, 'external_request_made' => false],
        ];
    }

    public function paid(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => 'paid', 'paid_at' => now(), 'failed_at' => null, 'failure_reason' => null,
            'gateway_transaction_id' => 'MOCK-'.fake()->unique()->uuid(),
        ]);
    }

    public function failed(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => 'failed', 'paid_at' => null, 'failed_at' => now(),
            'failure_reason' => 'Simulated bank rejection; no gateway was called.',
            'gateway_transaction_id' => 'MOCK-'.fake()->unique()->uuid(),
        ]);
    }
}
