<?php

namespace App\Services;

use App\Models\RentalApplication;
use App\Models\User;
use App\Notifications\AdminAccountStatusChanged;
use App\Notifications\AdminProfileUpdated;
use App\Notifications\PropertyModerated;
use App\Notifications\RentalApplicationAlert;
use App\Notifications\RentalPaymentDueReminder;
use App\Notifications\TenancyTerminationAlert;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

class RentalApplicationNotificationService
{
    public function afterCommit(int $applicationId, string $event): void
    {
        DB::afterCommit(fn () => $this->send($applicationId, $event));
    }

    public function send(int $applicationId, string $event): void
    {
        if (! in_array($event, ['submitted', 'approved', 'rejected', 'agreement_ready'], true)) {
            throw new \InvalidArgumentException('Unsupported application notification event.');
        }
        DB::transaction(function () use ($applicationId, $event): void {
            $application = RentalApplication::with(['property.landlordProfile.user', 'tenantProfile.user', 'rental'])->lockForUpdate()->findOrFail($applicationId);
            if ($event === 'agreement_ready' && ($application->status !== 'approved' || $application->rental?->status !== 'awaiting_acceptance' || ! $application->rental?->agreement_snapshot
                || (int) $application->rental->customer_id !== (int) $application->tenantProfile?->user_id)) {
                return;
            }
            if (! in_array($event, ['submitted', 'agreement_ready'], true) && $application->status !== $event) {
                return;
            }
            $recipient = $event === 'submitted' ? $application->property?->landlordProfile?->user : $application->tenantProfile?->user;
            if (! $recipient || $recipient->role !== ($event === 'submitted' ? 'landlord' : 'tenant')) {
                return;
            }
            $id = Uuid::uuid5(Uuid::NAMESPACE_URL, 'smart-rental/application/'.$applicationId.'/'.$event.'/'.$recipient->id)->toString();
            if ($recipient->notifications()->whereKey($id)->exists()) {
                return;
            }
            $title = $application->property?->title ?? 'Property';
            $message = $event === 'submitted' ? 'New rental application received' : 'Rental application '.($event === 'approved' ? 'accepted' : 'rejected');
            if ($event === 'agreement_ready') {
                $title = $application->rental->agreement_snapshot['property']['title'] ?? $title;
                $message = 'Tenancy agreement ready for your review';
            }
            $notification = new RentalApplicationAlert(['notification_type' => 'rental_application', 'event' => $event,
                'application_id' => $application->id, 'property_id' => $application->property_id, 'property_title' => $title,
                'status' => match ($event) {
                    'submitted' => 'pending', 'agreement_ready' => 'awaiting_acceptance', default => $event
                }, 'tenancy_id' => $event === 'agreement_ready' ? $application->rental->id : null, 'requested_slots' => $application->requested_slots,
                'message' => $message.' — '.$title.' (Application #'.$application->id.')']);
            $notification->id = $id;
            $recipient->notifyNow($notification);
        }, 3);
    }

    private function ownedApplications(User $user): Builder
    {
        $query = RentalApplication::query()->select('id');
        if ($user->role === 'landlord') {
            return $query->whereHas('property.landlordProfile', fn ($profile) => $profile->where('user_id', $user->id));
        }
        if ($user->role === 'tenant') {
            return $query->whereHas('tenantProfile', fn ($profile) => $profile->where('user_id', $user->id));
        }

        return $query->whereRaw('1 = 0');
    }

    public function visible(User $user): Builder
    {
        return $user->notifications()->getQuery()->where(function (Builder $query) use ($user): void {
            $query->where(function (Builder $applications) use ($user): void {
                $applications->where('type', RentalApplicationAlert::class)->whereIn('data->application_id', $this->ownedApplications($user));
            })->orWhereIn('type', [AdminProfileUpdated::class, AdminAccountStatusChanged::class, TenancyTerminationAlert::class]);
            if ($user->role === 'tenant') {
                $query->orWhere('type', RentalPaymentDueReminder::class);
            }
            if ($user->role === 'landlord') {
                $query->orWhere('type', PropertyModerated::class);
            }
        });
    }

    public function unseenCount(User $user): int
    {
        return $this->visible($user)->where('type', RentalApplicationAlert::class)->where('data->event', 'submitted')->whereNull('read_at')->count();
    }

    /** Only applications actually displayed on an authorized page are acknowledged. @param array<int, int> $ids */
    public function markSeen(User $user, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $this->visible($user)->where('type', RentalApplicationAlert::class)->whereIn('data->application_id', $ids)
            ->when($user->role === 'landlord', fn ($query) => $query->where('data->event', 'submitted'))
            ->when($user->role === 'tenant', fn ($query) => $query->whereIn('data->event', ['approved', 'rejected']))
            ->whereNull('read_at')->update(['read_at' => now()]);
    }

    public function markAgreementSeen(User $user, int $tenancyId): void
    {
        if ($user->role !== 'tenant') {
            return;
        }
        $this->visible($user)->where('type', RentalApplicationAlert::class)->where('data->event', 'agreement_ready')
            ->where('data->tenancy_id', $tenancyId)->whereNull('read_at')->update(['read_at' => now()]);
    }
}
