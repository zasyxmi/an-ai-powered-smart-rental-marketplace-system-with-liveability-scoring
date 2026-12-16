<?php

namespace App\Services\Payments;

use App\Models\PaymentTransaction;
use App\Models\Rental;
use App\Models\User;
use App\Services\RentalBillSummaryService;
use Illuminate\Database\Eloquent\Builder;

class LandlordPaymentHistoryService extends PaymentHistoryService
{
    public function rentals(User $user): Builder
    {
        return Rental::whereHas('rentalApplication.property.landlordProfile', fn (Builder $query) => $query->where('user_id', $user->id));
    }

    public function owned(User $user): Builder
    {
        return PaymentTransaction::query()->whereHas('rentalBill.rental', fn (Builder $query) => $query
            ->whereIn('rentals.id', $this->rentals($user)->select('rentals.id'))
            ->whereColumn('rentals.customer_id', 'payment_transactions.payer_id'));
    }

    /** @return array{outstanding: string, overdue: int} */
    public function obligations(User $user, RentalBillSummaryService $bills): array
    {
        $outstanding = 0;
        $overdue = 0;
        foreach ($this->rentals($user)->with(['paymentSchedules', 'payments.verifiedProviderPayment.paymentTransaction'])->lazyById(100) as $rental) {
            $summary = $bills->summarize($rental);
            $outstanding += $bills->cents($summary['outstanding']);
            foreach ($summary['bills'] as $row) {
                if ($row['payable'] && $row['bill']->due_date->toDateString() < now('Asia/Kuala_Lumpur')->toDateString()) {
                    $overdue++;
                }
            }
        }

        return ['outstanding' => $bills->money($outstanding), 'overdue' => $overdue];
    }
}
