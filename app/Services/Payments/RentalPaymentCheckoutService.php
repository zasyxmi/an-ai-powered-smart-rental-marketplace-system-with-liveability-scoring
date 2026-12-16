<?php

namespace App\Services\Payments;

use App\Contracts\Payments\PaymentGatewayInterface;
use App\Exceptions\PaymentTransactionException;
use App\Models\PaymentTransaction;
use App\Models\Rental;
use App\Models\RentalPaymentSchedule;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class RentalPaymentCheckoutService
{
    public function __construct(private PaymentTransactionService $transactions, private PaymentGatewayInterface $gateway) {}

    public function checkout(User $payer, int $rentalId, int $billId): string
    {
        $this->transactions->transactionsForBill($payer, $rentalId, $billId);
        $this->gateway->validateCheckout($payer);
        $attempt = $this->transactions->initiate($payer, $rentalId, $billId);
        if ($attempt->status === 'pending' && $attempt->provider_bill_code !== null) {
            return $this->redirectToProvider($rentalId, $billId, $attempt->provider_bill_code);
        }
        if ($attempt->status !== 'initiated' || $attempt->provider_dispatched_at !== null || $attempt->provider_bill_code !== null) {
            throw new PaymentTransactionException('verification_required');
        }
        try {
            $claimed = DB::transaction(function () use ($attempt, $rentalId, $billId): int {
                $rental = Rental::lockForUpdate()->findOrFail($rentalId);
                $bill = RentalPaymentSchedule::where('rental_id', $rentalId)->lockForUpdate()->findOrFail($billId);
                if (! $rental->coversRentalPeriod($bill->period_start->toDateString()) || $bill->status === 'cancelled' || $bill->paid_at !== null) {
                    throw new PaymentTransactionException('bill_not_currently_payable');
                }

                return PaymentTransaction::whereKey($attempt->id)->where('status', 'initiated')
                    ->whereNull('provider_dispatched_at')->whereNull('provider_bill_code')
                    ->update(['provider_dispatched_at' => now(), 'status' => 'verification_required', 'updated_at' => now()]);
            }, 3);
        } catch (QueryException) {
            throw new PaymentTransactionException('database_failure');
        }
        if ($claimed !== 1) {
            $attempt->refresh();
            if ($attempt->status === 'pending' && $attempt->provider_bill_code !== null) {
                return $this->redirectToProvider($rentalId, $billId, $attempt->provider_bill_code);
            }
            throw new PaymentTransactionException('verification_required');
        }
        try {
            $code = $this->gateway->createBill($attempt->fresh());
            $stored = PaymentTransaction::whereKey($attempt->id)->where('status', 'verification_required')->whereNull('provider_bill_code')
                ->whereNotNull('provider_dispatched_at')->update(['provider_bill_code' => $code, 'status' => 'pending', 'updated_at' => now()]);
            if ($stored !== 1) {
                throw new PaymentTransactionException('provider_outcome_uncertain');
            }

            return $this->redirectToProvider($rentalId, $billId, $code);
        } catch (QueryException) {
            throw new PaymentTransactionException('provider_outcome_uncertain');
        }
    }

    private function redirectToProvider(int $rentalId, int $billId, string $code): string
    {
        $bill = RentalPaymentSchedule::where('rental_id', $rentalId)->with('rental')->findOrFail($billId);
        if (! $bill->rental->coversRentalPeriod($bill->period_start->toDateString()) || $bill->status === 'cancelled' || $bill->paid_at !== null) {
            throw new PaymentTransactionException('bill_not_currently_payable');
        }

        return $this->gateway->checkoutUrl($code);
    }
}
