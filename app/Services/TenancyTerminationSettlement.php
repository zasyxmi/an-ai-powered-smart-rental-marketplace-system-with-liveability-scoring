<?php

namespace App\Services;

use App\Models\ProviderPayment;
use App\Models\Rental;
use App\Models\TenancyTermination;
use Illuminate\Validation\ValidationException;

class TenancyTerminationSettlement
{
    public const CLAUSE = 'For an early departure requested by the tenant, both parties may agree to a termination fee of up to one agreed monthly rental. They may agree to reduce or waive the fee. A fee requires explicit acceptance of the termination terms. No early termination fee applies at normal expiry.';

    public function __construct(private RentalBillSummaryService $bills) {}

    public function maximum(Rental $rental, string $type): int
    {
        $snapshot = $rental->agreement_snapshot;

        if ($type !== 'tenant_early' || ($snapshot['termination']['tenant_departure_cap_months'] ?? null) !== 1
            || ($snapshot['termination']['clause'] ?? null) !== self::CLAUSE
            || ! $rental->accepted_agreement_hash || ! hash_equals($rental->accepted_agreement_hash, $rental->agreement_hash ?? '')
            || $rental->accepted_agreement_version !== ($snapshot['version'] ?? null)
            || ! hash_equals($rental->accepted_agreement_hash, app(TenancyAgreementService::class)->hash($snapshot))) {
            return 0;
        }

        try {
            return $this->bills->cents($snapshot['terms']['monthly_rent'] ?? null);
        } catch (\UnexpectedValueException) {
            return 0;
        }
    }

    public function terms(Rental $rental, string $type, array $input): array
    {
        $cap = $this->maximum($rental, $type);
        $fee = $this->bills->cents($input['fee'] ?? '0');
        $held = isset($input['held']) ? $this->bills->cents($input['held']) : null;
        $deduction = $this->bills->cents($input['deduction'] ?? '0');
        if ($fee > $cap || $deduction > min($fee, $held ?? 0)) {
            throw ValidationException::withMessages(['fee' => 'The fee or deposit deduction exceeds the supported amount.']);
        }
        if (($held ?? 0) > 0 && empty($input['deposit_evidence'])) {
            throw ValidationException::withMessages(['deposit_evidence' => 'Describe how the external deposit held can be confirmed by both parties.']);
        }

        return ['fee_limit_minor' => $cap, 'fee_minor' => $fee, 'deposit_held_minor' => $held, 'deposit_penalty_offset_minor' => $deduction,
            'deposit_evidence' => $input['deposit_evidence'] ?? null, 'revision_reason' => $input['reason'] ?? null,
            'rent_treatment' => 'full_incurred_periods', 'notice_treatment' => match ($type) {
                'expiry' => 'recorded_contract_end',
                'abandonment' => 'manual_resolution',
                default => 'mutually_agreed_effective_date',
            }];
    }

    public function calculate(Rental $rental, TenancyTermination $termination, bool $adjust = false): array
    {
        $rental->loadMissing('paymentSchedules.paymentTransactions');
        $summary = $this->bills->summarize($rental);
        $incurred = $verified = $credit = 0;
        $future = $cancelled = $review = [];
        $date = $termination->effective_date->toDateString();

        foreach ($summary['bills'] as $row) {
            $bill = $row['bill'];
            $confirmed = $this->bills->cents($row['confirmed']);
            if ($bill->period_start->toDateString() <= $date) {
                if ($bill->status !== 'cancelled') {
                    $incurred += $this->bills->cents($row['remaining']);
                    $verified += $confirmed;
                    if (($bill->status === 'paid' || $bill->paid_at !== null) && $row['remaining'] !== '0.00') {
                        $review[] = $bill->id;
                    }
                }

                continue;
            }

            $credit += $confirmed;
            $future[] = $bill->id;
            $hasAttempts = $bill->paymentTransactions->isNotEmpty();
            if ($bill->status === 'cancelled') {
                $cancelled[] = $bill->id;
            } elseif ($confirmed === 0 && ! $hasAttempts && $bill->paid_at === null && in_array($bill->status, ['scheduled', 'unpaid', 'overdue'], true)) {
                if ($adjust) {
                    $bill->forceFill(['status' => 'cancelled'])->save();
                    $cancelled[] = $bill->id;
                }
            } elseif ($row['remaining'] !== '0.00' || $bill->paymentTransactions->contains(fn ($attempt) => $attempt->status !== 'successful' || $attempt->failure_code !== null)) {
                $review[] = $bill->id;
            }
        }

        $late = ProviderPayment::query()->where('provider', 'toyyibpay')->where('environment', 'sandbox')
            ->where('provider_status', '1')->where('reference_matches', true)->whereNotNull('recognition_key')
            ->where('review_reason', 'termination_credit_review')->whereHas('paymentTransaction', fn ($attempt) => $attempt
            ->whereIn('rental_bill_id', $future)->where('status', 'successful')->where('failure_code', 'termination_credit_review'))->sum('amount_minor');
        $terms = $termination->terms;
        $deposit = $terms['deposit_held_minor'];
        $offset = $terms['deposit_penalty_offset_minor'];

        return [
            'incurred_balance_minor' => $incurred, 'incurred_credits_minor' => $verified,
            'penalty_minor' => $terms['fee_minor'], 'deposit_held_minor' => $deposit, 'deposit_offset_minor' => $offset,
            'remaining_minor' => $incurred + $terms['fee_minor'] - $offset,
            'deposit_refund_due_minor' => $deposit === null ? null : $deposit - $offset,
            'prepaid_credit_minor' => $credit, 'late_verified_credit_minor' => (int) $late, 'future_bill_ids' => $future, 'cancelled_bill_ids' => $cancelled,
            'manual_review_bill_ids' => $review, 'unallocated_minor' => $this->bills->cents($summary['unallocated']),
            'ignored_payment_count' => $summary['ignored_payments'],
        ];
    }
}
