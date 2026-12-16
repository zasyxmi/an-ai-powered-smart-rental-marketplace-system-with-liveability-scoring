<?php

namespace App\Services;

use App\Models\Rental;
use Carbon\CarbonImmutable;

class RentalBillSummaryService
{
    public function cents(mixed $amount): int
    {
        if (! is_numeric($amount) || preg_match('/\A([0-9]{1,12})(?:\.([0-9]{1,2}))?\z/', (string) $amount, $parts) !== 1) {
            throw new \UnexpectedValueException('Invalid recorded rental amount.');
        }

        return (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
    }

    public function money(int $amount): string
    {
        return intdiv($amount, 100).'.'.str_pad((string) ($amount % 100), 2, '0', STR_PAD_LEFT);
    }

    /**
     * Reconcile persisted monthly payment evidence without changing invoice lifecycle state.
     *
     * @return array{bills: array<int, array>, contract: ?string, confirmed: string, remaining_contract: ?string, outstanding: string, upcoming: string, completed_count: int, scheduled_count: int, bill_count: int, next_due: ?array, next_upcoming: ?array, ignored_payments: int, unallocated: string, schedule_mismatch: bool, timezone: string}
     */
    public function summarize(Rental $rental): array
    {
        $today = CarbonImmutable::now('Asia/Kuala_Lumpur')->toDateString();
        $rental->loadMissing(['paymentSchedules', 'payments.verifiedProviderPayment.paymentTransaction']);
        $accepted = $rental->customer_accepted_at !== null && $rental->activated_at !== null;
        $paidByPeriod = [];
        $paidByBill = [];
        $seen = [];
        $ignored = 0;
        foreach ($rental->payments as $payment) {
            $raw = $payment->getAttributes();
            if (($raw['verified_provider_payment_id'] ?? null) !== null) {
                $proof = $payment->verifiedProviderPayment;
                $attempt = $proof?->paymentTransaction;
                $bill = $rental->paymentSchedules->firstWhere('id', $raw['rental_payment_schedule_id'] ?? null);
                if ($proof && $attempt && $bill && ($raw['status'] ?? $raw['payment_status'] ?? null) === 'paid' && $payment->paid_at !== null
                    && $attempt->status === 'successful' && $attempt->provider === 'toyyibpay' && $attempt->environment === 'sandbox' && $attempt->currency === 'MYR'
                    && $proof->provider_status === '1' && $proof->reference_matches && $proof->provider_reference === $attempt->provider_transaction_id
                    && $proof->provider_bill_code === $attempt->provider_bill_code && $proof->provider === $attempt->provider && $proof->environment === $attempt->environment
                    && $attempt->rental_bill_id === $bill->id && (int) $attempt->payer_id === (int) $rental->customer_id && $bill->currency === 'MYR'
                    && $proof->amount_minor === $attempt->amount_minor && $proof->amount_minor === $this->cents($bill->amount_due)) {
                    $paidByBill[$bill->id] = $proof->amount_minor;
                } else {
                    $ignored++;
                }

                continue;
            }
            $response = is_array($payment->gateway_response) ? $payment->gateway_response : [];
            $transaction = (string) ($raw['gateway_transaction_id'] ?? '');
            $gateway = (string) ($raw['gateway'] ?? '');
            if (($raw['status'] ?? $raw['payment_status'] ?? null) !== 'paid' || $payment->paid_at === null) {
                continue;
            }
            if (! in_array($raw['payment_type'] ?? null, ['monthly_rent', 'rental'], true) || $gateway === '' || str_contains(strtolower($gateway), 'mock') || ($response['mock'] ?? false) || $transaction === '' || preg_match('/\A(MOCK|DEV)[-_:]/i', $transaction) || $payment->billing_period_start === null || $payment->billing_period_end === null || (int) ($raw['user_id'] ?? 0) !== (int) $rental->customer_id || ($raw['currency'] ?? '') !== ($rental->currency ?? 'MYR')) {
                $ignored++;

                continue;
            }
            $key = $gateway.'|'.$transaction;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            try {
                $net = max(0, $this->cents($raw['amount'] ?? '') - $this->cents($raw['refunded_amount'] ?? '0.00'));
            } catch (\UnexpectedValueException) {
                $ignored++;

                continue;
            }
            $period = $payment->billing_period_start->toDateString().'|'.$payment->billing_period_end->toDateString();
            $paidByPeriod[$period] = ($paidByPeriod[$period] ?? 0) + $net;
        }
        $periodCounts = $rental->paymentSchedules->countBy(fn ($s) => $s->period_start->toDateString().'|'.$s->period_end->toDateString());
        $rows = [];
        $paid = 0;
        $outstanding = 0;
        $upcoming = 0;
        $completed = 0;
        $scheduled = 0;
        $billed = 0;
        $unallocated = array_sum($paidByPeriod) + array_sum($paidByBill);
        foreach ($rental->paymentSchedules as $bill) {
            $amount = $this->cents($bill->amount_due);
            $billed += $amount;
            $period = $bill->period_start->toDateString().'|'.$bill->period_end->toDateString();
            $legacyConfirmed = $periodCounts[$period] === 1 && $bill->currency === ($rental->currency ?? 'MYR') ? ($paidByPeriod[$period] ?? 0) : 0;
            $confirmed = min($amount, ($paidByBill[$bill->id] ?? 0) + $legacyConfirmed);
            $paid += $confirmed;
            $unallocated -= $confirmed;
            $remaining = $amount - $confirmed;
            $eligible = $accepted && $rental->coversRentalPeriod($bill->period_start->toDateString()) && $bill->status !== 'cancelled' && $rental->start_date !== null && $bill->due_date->toDateString() >= $rental->start_date->toDateString();
            $future = $bill->due_date->toDateString() > $today;
            /** Current debt excludes future deadlines; checkout eligibility also permits early settlement. */
            $payable = $eligible && ! $future && $remaining > 0;
            $checkoutEligible = $eligible && $remaining > 0 && $bill->paid_at === null
                && in_array($bill->status, ['scheduled', 'unpaid', 'overdue'], true);
            $label = match (true) {
                $amount > 0 && $remaining === 0 => 'Verified paid',
                $rental->excludesRentalPeriod($bill->period_start->toDateString()) => 'Excluded by tenancy termination',
                ! $eligible => 'Non-payable',
                $future => 'Scheduled / upcoming',
                $bill->due_date->toDateString() < $today => 'Overdue (display only)',
                default => 'Currently due / unpaid',
            };
            if ($amount > 0 && $remaining === 0) {
                $completed++;
            } elseif ($future && $bill->status !== 'cancelled' && ! $rental->excludesRentalPeriod($bill->period_start->toDateString())) {
                $scheduled++;
            }
            if ($payable) {
                $outstanding += $remaining;
            }
            if ($eligible && $future) {
                $upcoming += $remaining;
            }
            $rows[$bill->id] = ['bill' => $bill, 'amount' => $this->money($amount), 'confirmed' => $this->money($confirmed), 'remaining' => $this->money($remaining), 'label' => $label, 'payable' => $payable, 'checkout_eligible' => $checkoutEligible, 'future' => $future, 'eligible' => $eligible];
        }
        $ordered = collect($rows)->sortBy(fn ($row) => $row['bill']->due_date->toDateString().'|'.str_pad((string) $row['bill']->billing_sequence, 5, '0', STR_PAD_LEFT));
        $contractKnown = ($rental->agreement_snapshot['terms']['total_contractual_rent'] ?? $rental->total_contractual_rent) !== null || count($rows) > 0;
        $contract = $this->cents($rental->agreement_snapshot['terms']['total_contractual_rent'] ?? $rental->total_contractual_rent ?? $this->money($billed));

        return [
            'bills' => $rows,
            'contract' => $contractKnown ? $this->money($contract) : null,
            'confirmed' => $this->money($paid),
            'verified_sandbox' => $this->money(array_sum($paidByBill)),
            'remaining_contract' => $contractKnown ? $this->money(max(0, $contract - $paid)) : null,
            'outstanding' => $this->money($outstanding),
            'upcoming' => $this->money($upcoming),
            'completed_count' => $completed,
            'scheduled_count' => $scheduled,
            'bill_count' => count($rows),
            'next_due' => $ordered->first(fn ($row) => $row['payable']),
            'next_upcoming' => $ordered->first(fn ($row) => $row['eligible'] && $row['future'] && $this->cents($row['remaining']) > 0),
            'ignored_payments' => $ignored,
            'unallocated' => $this->money($unallocated),
            'schedule_mismatch' => $contract !== $billed,
            'timezone' => 'Asia/Kuala_Lumpur',
        ];
    }
}
