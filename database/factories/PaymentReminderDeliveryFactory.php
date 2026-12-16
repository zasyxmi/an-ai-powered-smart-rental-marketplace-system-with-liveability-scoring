<?php

namespace Database\Factories;

use App\Models\RentalPaymentSchedule;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** Supply an existing rental_payment_schedule_id; never generates a rental bill. */
class PaymentReminderDeliveryFactory extends Factory
{
    public function definition(): array
    {
        return ['recipient_id' => fn (array $attributes): int => RentalPaymentSchedule::findOrFail($attributes['rental_payment_schedule_id'])->rental->customer_id,
            'stage' => 'due_today', 'channel' => 'gmail', 'status' => 'pending', 'notification_id' => (string) Str::uuid(), 'attempts' => 0];
    }
}
