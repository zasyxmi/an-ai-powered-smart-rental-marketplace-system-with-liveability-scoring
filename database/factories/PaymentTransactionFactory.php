<?php

namespace Database\Factories;

use App\Models\PaymentTransaction;
use App\Models\RentalPaymentSchedule;
use App\Services\Payments\MoneyConverter;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<PaymentTransaction> */
class PaymentTransactionFactory extends Factory
{
    public function definition(): array
    {
        return ['payer_id' => fn (array $attributes): int => RentalPaymentSchedule::findOrFail($attributes['rental_bill_id'])->rental->customer_id,
            'transaction_reference' => (string) Str::ulid(), 'provider' => 'toyyibpay', 'environment' => 'sandbox',
            'currency' => 'MYR', 'amount_minor' => fn (array $attributes): int => (new MoneyConverter)->toMinor(RentalPaymentSchedule::findOrFail($attributes['rental_bill_id'])->amount_due), 'status' => 'initiated', 'payment_source' => 'manual', 'initiated_at' => now()];
    }
}
