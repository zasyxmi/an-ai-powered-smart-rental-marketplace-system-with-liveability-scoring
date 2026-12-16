<?php

namespace Database\Factories;

use App\Models\RentalPaymentSchedule;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<RentalPaymentSchedule> */
class RentalPaymentScheduleFactory extends Factory
{
    public function definition(): array
    {
        return ['billing_sequence' => 1, 'period_start' => today()->startOfMonth(),
            'period_end' => today()->endOfMonth(), 'due_date' => today(), 'amount_due' => '180.00', 'currency' => 'MYR', 'status' => 'scheduled'];
    }
}
