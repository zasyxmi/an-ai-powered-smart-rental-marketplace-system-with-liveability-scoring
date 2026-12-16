<?php

namespace App\Services\Payments;

use App\Exceptions\PaymentTransactionException;
use App\Models\Rental;
use App\Models\RentalPaymentSchedule;
use App\Services\RentalBillSummaryService;

class PaymentAllocationService
{
    public function __construct(private PlatformFeeCalculator $calculator, private ToyyibPaySplitPolicy $split) {}

    /** @return array<string, mixed> */
    public function snapshot(RentalPaymentSchedule $bill, int $gross): array
    {
        $allocation = $this->calculator->calculate($gross, config('payment.platform_fee.enabled', false),
            config('payment.platform_fee.rate_percent'), config('payment.platform_fee.mode', 'percentage_of_rent'));
        $landlord = (int) ($bill->rental->landlord_id ?? $bill->rental->property?->landlordProfile?->user_id);
        $requested = config('payment.split_enabled', false);
        if (! is_bool($requested)) {
            throw new PaymentTransactionException('invalid_split_configuration');
        }
        $split = null;
        if ($requested) {
            if (! $allocation['enabled'] || $allocation['commission_minor'] < 1 || $landlord < 1) {
                throw new PaymentTransactionException('split_allocation_unavailable');
            }
            $split = $this->split->prepare($landlord, $allocation['landlord_minor']);
        } elseif ($allocation['commission_minor'] > 0 && config('payment.platform_fee.manual_settlement_allowed') !== true) {
            throw new PaymentTransactionException('manual_allocation_not_authorized');
        }
        if ($allocation['commission_minor'] > 0 && $landlord < 1) {
            throw new PaymentTransactionException('landlord_allocation_unavailable');
        }

        return $allocation + ['landlord_id' => $landlord ?: null, 'split_requested' => $requested, 'split' => $split,
            'collection_mode' => $requested ? 'provider_split_requested' : ($allocation['commission_minor'] > 0 ? 'manual_allocation' : 'ordinary'),
            'settlement_status' => 'not_verified'];
    }

    /** Authorized landlord details only. @return list<array<string, mixed>> */
    public function landlordSummary(Rental $rental, RentalBillSummaryService $bills, MoneyConverter $money): array
    {
        $summary = $bills->summarize($rental);
        $rental->loadMissing(['paymentSchedules.paymentTransactions' => fn ($query) => $query->latest('id')->limit(1)]);
        $rows = [];
        foreach ($rental->paymentSchedules as $bill) {
            $credit = $rental->payments->firstWhere('rental_payment_schedule_id', $bill->id);
            $proof = $credit?->verifiedProviderPayment;
            $attempt = $proof?->paymentTransaction ?? $bill->paymentTransactions->first();
            $snapshot = $attempt?->allocation_snapshot;
            $recognized = $credit && $proof && $snapshot && $attempt->allocation_recognized_at && $attempt->status === 'successful'
                && ($summary['bills'][$bill->id]['confirmed'] ?? '0.00') === $money->toMajor($attempt->amount_minor);
            $rows[] = ['sequence' => $bill->billing_sequence, 'gross' => $bill->amount_due,
                'collected' => $summary['bills'][$bill->id]['confirmed'] ?? '0.00',
                'planned_commission' => $snapshot ? $money->toMajor($snapshot['commission_minor']) : null,
                'recognized_commission' => $recognized ? $money->toMajor($snapshot['commission_minor']) : '0.00',
                'expected_landlord' => $snapshot ? $money->toMajor($snapshot['landlord_minor']) : null,
                'gateway_charge' => isset($proof?->allocation_evidence['gateway_charge_minor']) ? $money->toMajor($proof->allocation_evidence['gateway_charge_minor']) : null,
                'split_reported' => $proof?->allocation_evidence['split_matches_snapshot'] ?? null,
                'split_requested' => $snapshot['split_requested'] ?? null,
                'settlement' => ($proof?->allocation_evidence['provider_settlement_reported'] ?? null) === true ? 'Settlement not verified (recipient); provider reports bill-level settlement' : 'Settlement not verified'];
        }

        return $rows;
    }
}
