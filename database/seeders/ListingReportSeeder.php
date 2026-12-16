<?php

namespace Database\Seeders;

use App\Models\ListingReport;

class ListingReportSeeder extends DevelopmentSeeder
{
    protected function seed(): void
    {
        $reports = [
            ['SA-03', 'pending', 'Photos need clarification', 'Guest reporter', 'guest.reporter@smart-rental.test'],
            ['PJ-03', 'in_review', 'Possible duplicate listing', 'Lee Xin Yi', 'tenant7@smart-rental.test'],
            ['KL-01', 'resolved', 'Incorrect advertised information', 'Siti Farhana Zainal', 'tenant5@smart-rental.test'],
            ['KL-02', 'dismissed', 'Suspected misleading description', 'Guest reviewer', 'guest.reviewer@smart-rental.test'],
        ];
        foreach ($reports as [$code, $status, $reason, $name, $email]) {
            $reviewed = $status !== 'pending';
            $reporter = str_starts_with($email, 'tenant') ? $this->user($email) : null;
            $this->saveFixture(ListingReport::class, ['property_id' => $this->property($code)->id, 'reporter_email' => $email, 'reason' => $reason], [
                'reporter_id' => $reporter?->id, 'reporter_name' => $name,
                'description' => 'Development moderation scenario: '.$reason.'. No real complaint has been made.',
                'ip_address' => '192.0.2.10', 'status' => $status,
                'reviewed_by' => $reviewed ? $this->user('admin@smart-rental.test')->id : null,
                'reviewed_at' => in_array($status, ['resolved', 'dismissed'], true) ? '2026-09-28 15:00:00' : null,
                'moderation_notes' => $reviewed ? 'Mock admin review: '.($status === 'in_review' ? 'awaiting landlord explanation' : $status) : null,
                'moderation_action' => match ($status) {
                    'resolved' => 'listing_corrected', 'dismissed' => 'no_violation', default => null
                },
            ]);
        }
    }
}
