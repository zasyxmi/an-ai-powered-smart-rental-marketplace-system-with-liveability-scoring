<?php

namespace App\Services\Payments;

use App\Models\PaymentTransaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class TenantPaymentHistoryService extends PaymentHistoryService
{
    public function owned(User $user): Builder
    {
        return PaymentTransaction::query()->where('payer_id', $user->id)
            ->whereHas('rentalBill.rental', fn (Builder $query) => $query->where('customer_id', $user->id));
    }
}
