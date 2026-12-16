<?php

namespace Database\Factories;

use App\Models\ProviderPayment;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ProviderPayment> */
class ProviderPaymentFactory extends Factory
{
    /** Supply an existing payment_transaction_id; this factory never creates another obligation. */
    public function definition(): array
    {
        return ['provider' => 'toyyibpay', 'environment' => 'sandbox', 'provider_bill_code' => 'syntheticbill01',
            'provider_reference' => 'TP'.fake()->unique()->numerify('############'), 'provider_status' => '1', 'amount_minor' => 18000,
            'reference_matches' => true, 'channel' => 'FPX B2C'];
    }
}
