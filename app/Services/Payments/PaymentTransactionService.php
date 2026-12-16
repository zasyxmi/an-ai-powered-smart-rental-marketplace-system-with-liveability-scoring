<?php

namespace App\Services\Payments;

use App\Contracts\Payments\PaymentGatewayInterface;
use App\Exceptions\PaymentTransactionException;
use App\Models\PaymentTransaction;
use App\Models\Rental;
use App\Models\RentalPaymentSchedule;
use App\Models\User;
use App\Services\RentalBillSummaryService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class PaymentTransactionService
{
    public function __construct(private PaymentGatewayInterface $gateway, private MoneyConverter $money, private RentalBillSummaryService $bills, private PaymentAllocationService $allocations) {}

    public function initiate(User $payer, int $rentalId, int $billId): PaymentTransaction
    {
        $configuration = $this->gateway->validateConfiguration();
        if (! $configuration->configurationValid) {
            throw new PaymentTransactionException($configuration->error ?? 'invalid_configuration');
        }
        try {
            return DB::transaction(function () use ($payer, $rentalId, $billId): PaymentTransaction {
                $bill = $this->ownedBill($payer, $rentalId, $billId, true);
                if (! in_array($bill->status, ['scheduled', 'unpaid', 'overdue'], true) || $bill->paid_at !== null) {
                    throw new PaymentTransactionException('bill_not_payable');
                }
                try {
                    $amount = $this->money->toMinor($bill->amount_due, $bill->currency);
                } catch (InvalidArgumentException) {
                    throw new PaymentTransactionException('invalid_bill_amount');
                }
                if ($amount < 1) {
                    throw new PaymentTransactionException('invalid_bill_amount');
                }
                $summary = $this->bills->summarize($bill->rental);
                $row = $summary['bills'][$billId] ?? null;
                if ($row === null || ! $row['checkout_eligible']) {
                    throw new PaymentTransactionException('bill_not_currently_payable');
                }
                if ($row['confirmed'] !== '0.00') {
                    throw new PaymentTransactionException('existing_payment_requires_reconciliation');
                }
                if ($bill->paymentTransactions()->where('status', 'successful')->exists()) {
                    throw new PaymentTransactionException('existing_success_requires_reconciliation');
                }
                if ($bill->paymentTransactions()->whereIn('status', ['failed', 'cancelled'])->where(function ($query): void {
                    $query->whereNotNull('provider_dispatched_at')->orWhereNotNull('provider_bill_code');
                })->exists()) {
                    throw new PaymentTransactionException('external_bill_requires_reconciliation');
                }
                $existing = $bill->paymentTransactions()->unresolved()->first();
                if ($existing !== null) {
                    if ($existing->payer_id !== $payer->id || $existing->amount_minor !== $amount || $existing->currency !== $bill->currency || $existing->provider !== 'toyyibpay' || $existing->environment !== 'sandbox' || $existing->payment_source !== 'manual') {
                        throw new PaymentTransactionException('unresolved_attempt_requires_reconciliation');
                    }

                    return $existing;
                }
                for ($attempt = 0; $attempt < 3; $attempt++) {
                    $reference = (string) Str::ulid();
                    try {
                        return DB::transaction(function () use ($bill, $payer, $amount, $reference): PaymentTransaction {
                            $transaction = new PaymentTransaction;
                            $transaction->forceFill(['rental_bill_id' => $bill->id, 'payer_id' => $payer->id, 'transaction_reference' => $reference,
                                'provider' => 'toyyibpay', 'environment' => 'sandbox', 'currency' => 'MYR', 'amount_minor' => $amount,
                                'status' => 'initiated', 'payment_source' => 'manual', 'initiated_at' => now(),
                                'allocation_snapshot' => $this->allocations->snapshot($bill, $amount)])->save();

                            return $transaction;
                        });
                    } catch (UniqueConstraintViolationException) {
                        if (! PaymentTransaction::where('transaction_reference', $reference)->exists()) {
                            throw new PaymentTransactionException('attempt_conflict');
                        }
                    }
                }
                throw new PaymentTransactionException('reference_collision');
            }, 3);
        } catch (QueryException) {
            throw new PaymentTransactionException('database_failure');
        }
    }

    /** @return Collection<int, array{reference: string, status: string, amount_minor: int, currency: string}> */
    public function transactionsForBill(User $payer, int $rentalId, int $billId): Collection
    {
        return $this->ownedBill($payer, $rentalId, $billId)->paymentTransactions()->latest('id')->limit(50)->get()->map(fn (PaymentTransaction $transaction): array => $transaction->safeMetadata());
    }

    private function ownedBill(User $payer, int $rentalId, int $billId, bool $lock = false): RentalPaymentSchedule
    {
        if ($payer->role !== 'tenant' || $payer->account_status !== 'active') {
            throw new AuthorizationException('This rental obligation is unavailable to this account.');
        }
        $rentalQuery = Rental::where('customer_id', $payer->id)->whereKey($rentalId);
        $billQuery = RentalPaymentSchedule::where('rental_id', $rentalId)->whereKey($billId);
        if ($lock) {
            $rentalQuery->lockForUpdate();
            $billQuery->lockForUpdate();
        }
        $rental = $rentalQuery->firstOrFail();
        $bill = $billQuery->firstOrFail();
        $bill->setRelation('rental', $rental);

        return $bill;
    }
}
