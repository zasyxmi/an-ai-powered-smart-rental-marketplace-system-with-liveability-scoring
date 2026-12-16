<?php

namespace App\Services;

use App\Jobs\SendTenancyTerminationEmail;
use App\Models\Rental;
use App\Models\TenancyTermination;
use App\Notifications\TenancyTerminationAlert;
use Illuminate\Support\Facades\Log;
use Ramsey\Uuid\Uuid;
use Throwable;

class TenancyTerminationNotifications
{
    public function event(int $id, int $eventId, ?int $actorId, string $event): void
    {
        try {
            $termination = TenancyTermination::with(['rental.customer', 'rental.landlord'])->findOrFail($id);
            $message = match ($event) {
                'proposed' => $termination->type === 'abandonment' ? 'A tenancy concern was reported and requires manual review.' : 'A tenancy termination proposal is ready to review.',
                'revise' => 'Review the revised tenancy termination terms.',
                'accept' => 'The termination terms were agreed. Confirm handover once the property has been vacated.',
                'reject' => 'The tenancy termination proposal was declined.',
                'cancel' => 'The tenancy termination proposal was withdrawn.',
                'hold' => 'The tenancy termination is on hold for review.',
                'handover' => 'A tenancy participant confirmed handover.',
                'refund_report' => 'The landlord reported an external deposit refund. Review the recorded amount.',
                'refund_acknowledge' => 'The tenant acknowledged receipt of the external deposit refund.',
                'finalized' => 'The tenancy has ended. The settlement statement is available.',
            };

            $this->notify($termination->rental, 'event/'.$eventId, $message, $event === 'finalized' ? null : $actorId, true);
        } catch (Throwable) {
            $this->reportFailure('Tenancy termination notification could not be prepared.', ['termination_id' => $id]);
        }
    }

    public function expiry(Rental $rental): void
    {
        $this->notify($rental, 'expiry/'.$rental->end_date->toDateString(),
            'Your tenancy contract is approaching its recorded end date. Review the handover arrangements.');
    }

    private function reportFailure(string $message, array $context): void
    {
        try {
            Log::warning($message, $context);
        } catch (Throwable) {
            // A logging outage cannot change a committed tenancy outcome.
        }
    }

    private function notify(Rental $rental, string $key, string $message, ?int $exclude = null, bool $email = false): void
    {
        foreach (['tenant' => $rental->customer, 'landlord' => $rental->landlord] as $role => $user) {
            if (! $user || $user->role !== $role || $user->id === $exclude || $user->account_status !== 'active' || ! $user->hasVerifiedEmail()) {
                continue;
            }
            try {
                $uuid = Uuid::uuid5(Uuid::NAMESPACE_URL, 'smart-rental/termination/'.$rental->id.'/'.$key.'/'.$user->id)->toString();
                if ($user->notifications()->whereKey($uuid)->exists()) {
                    continue;
                }
                $alert = new TenancyTerminationAlert(['tenancy_id' => $rental->id, 'message' => $message]);
                $alert->id = $uuid;
                $user->notifyNow($alert);
                if ($email && config('gmail.enabled') === true) {
                    SendTenancyTerminationEmail::dispatch($user->id, $rental->id);
                }
            } catch (Throwable) {
                $this->reportFailure('Tenancy termination notification could not be dispatched.', ['tenancy_id' => $rental->id]);
            }
        }
    }
}
