<?php

namespace Database\Seeders;

use App\Models\Rental;

class RentalSeeder extends DevelopmentSeeder
{
    protected function seed(): void
    {
        foreach (self::applications() as $code => $fixture) {
            if ($fixture['rental'] === null) {
                continue;
            }
            $application = $this->application($code);
            $property = $application->property;
            $this->saveFixture(Rental::class, ['rental_application_id' => $application->id], [
                'start_date' => $application->move_in_date, 'end_date' => $fixture['rental'] === 'active' ? '2027-09-30' : '2027-10-31',
                'actual_end_date' => null, 'occupied_slots' => 0,
                'monthly_rent' => $property->monthly_rent, 'deposit_amount' => $property->deposit_amount,
                'service_fee' => $property->platform_fee, 'currency' => 'MYR',
                'status' => 'pending_payment', 'activated_at' => null, 'terminated_at' => null,
                'termination_reason' => null, 'notes' => 'Development fixture: initial payment is first month rent plus one-month deposit plus service fee. Approval alone does not activate occupancy.',
            ]);
        }
    }
}
