<?php

namespace App\Policies;

use App\Models\Rental;
use App\Models\User;

class TenancyTerminationPolicy
{
    public function participate(User $actor, Rental $rental): bool
    {
        if ($actor->account_status !== 'active' || ! $actor->hasVerifiedEmail()) {
            return false;
        }

        return match ($actor->role) {
            'tenant' => (int) $rental->customer_id === (int) $actor->id
                && (int) $rental->rentalApplication?->tenantProfile?->user_id === (int) $actor->id,
            'landlord' => (int) $rental->landlord_id === (int) $actor->id,
            default => false,
        };
    }

    public function monitor(User $actor): bool
    {
        return $actor->account_status === 'active' && $actor->role === 'admin';
    }
}
