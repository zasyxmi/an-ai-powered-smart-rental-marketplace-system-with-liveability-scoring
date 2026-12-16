<?php

namespace Database\Seeders;

use App\Models\RentalApplication;

class RentalApplicationSeeder extends DevelopmentSeeder
{
    protected function seed(): void
    {
        foreach (self::applications() as $code => $fixture) {
            $property = $this->property($fixture['property']);
            $tenant = $this->user('tenant'.$fixture['tenant'].'@smart-rental.test')->tenantProfile;
            $reviewed = in_array($fixture['status'], ['approved', 'rejected'], true);
            $this->saveFixture(RentalApplication::class, ['property_id' => $property->id, 'tenant_profile_id' => $tenant->id, 'message' => self::applicationMessage($code)], [
                'move_in_date' => $fixture['rental'] === 'active' ? '2026-10-01' : '2026-11-01',
                'duration_months' => 12, 'requested_slots' => 1, 'preferences' => $tenant->preferences,
                'preference_match_score' => 90 - $fixture['tenant'],
                'preference_match_details' => ['mock' => true, 'matched' => ['wifi', 'cooking_allowed', 'smoking_allowed'], 'source' => 'development_mock'],
                'status' => $fixture['status'], 'submitted_at' => '2026-09-15 09:00:00',
                'reviewed_by' => $reviewed ? $property->landlordProfile->user_id : null,
                'reviewed_at' => $reviewed ? '2026-09-20 10:00:00' : null,
                'rejection_reason' => $fixture['status'] === 'rejected' ? 'Requested move-in schedule does not match this listing.' : null,
                'cancelled_at' => $fixture['status'] === 'cancelled' ? '2026-09-18 12:00:00' : null,
            ]);
        }
    }
}
