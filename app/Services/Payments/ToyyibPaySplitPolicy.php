<?php

namespace App\Services\Payments;

use App\Exceptions\PaymentTransactionException;
use Carbon\CarbonImmutable;

class ToyyibPaySplitPolicy
{
    public function __construct(private MoneyConverter $money) {}

    /** @param array<string, mixed>|null $record */
    private function confirmed(?array $record): bool
    {
        if (! $record || ($record['confirmed'] ?? null) !== true || ($record['environment'] ?? null) !== 'sandbox'
            || ! is_string($record['evidence_reference'] ?? null) || ! preg_match('/\A[A-Za-z0-9_.:-]{1,120}\z/', $record['evidence_reference'])
            || ! is_string($record['confirmed_at'] ?? null) || ! preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})\z/', $record['confirmed_at'])) {
            return false;
        }
        try {
            $date = CarbonImmutable::parse($record['confirmed_at']);

            return $date->toIso8601String() === str_replace('Z', '+00:00', $record['confirmed_at']) && $date->lessThanOrEqualTo(now());
        } catch (\Throwable) {
            return false;
        }
    }

    public function capabilityConfirmed(): bool
    {
        $contract = config('payment.toyyibpay.split_contract');

        return is_array($contract) && $this->confirmed($contract)
            && in_array($contract['amount_unit'] ?? null, ['minor', 'major'], true)
            && ($contract['amount_semantics'] ?? null) === 'landlord_gross_allocation'
            && ($contract['remainder'] ?? null) === 'owner_commission'
            && ($contract['gateway_charge_handling_confirmed'] ?? null) === true
            && ($contract['fixed_fpx_eligibility_confirmed'] ?? null) === true;
    }

    /** @return array{recipient: string, amount: string, unit: string, contract_evidence: string, recipient_evidence: string} */
    public function prepare(int $landlordId, int $allocation): array
    {
        if (! $this->capabilityConfirmed() || $allocation < 1) {
            throw new PaymentTransactionException('split_capability_unverified');
        }
        $recipients = config('payment.toyyibpay.split_recipients', []);
        $recipient = is_array($recipients) ? ($recipients[$landlordId] ?? null) : null;
        if (! is_array($recipient) || ! $this->confirmed($recipient) || ! is_string($recipient['id'] ?? null)
            || ! preg_match('/\A[A-Za-z0-9_]{1,30}\z/', $recipient['id'])) {
            throw new PaymentTransactionException('split_recipient_unverified');
        }
        $contract = config('payment.toyyibpay.split_contract');

        return ['recipient' => $recipient['id'], 'amount' => $contract['amount_unit'] === 'minor' ? (string) $allocation : $this->money->toMajor($allocation),
            'unit' => $contract['amount_unit'], 'contract_evidence' => $contract['evidence_reference'], 'recipient_evidence' => $recipient['evidence_reference']];
    }

    /** @param array<string, mixed>|null $snapshot @return array<string, int|string> */
    public function requestFields(?array $snapshot, int $gross, int $priceSetting = 1, int $channel = 0): array
    {
        if (! ($snapshot['split_requested'] ?? false)) {
            return ['billSplitPayment' => 0];
        }
        if (config('payment.split_enabled') !== true || ! $this->capabilityConfirmed() || $priceSetting !== 1 || $channel !== 0) {
            throw new PaymentTransactionException('split_dispatch_not_permitted');
        }
        $expected = $this->prepare($snapshot['landlord_id'], $snapshot['landlord_minor']);
        if (($snapshot['split'] ?? null) !== $expected || $gross !== $snapshot['commission_minor'] + $snapshot['landlord_minor']) {
            throw new PaymentTransactionException('split_snapshot_mismatch');
        }

        return ['billSplitPayment' => 1, 'billSplitPaymentArgs' => json_encode([['id' => $expected['recipient'], 'amount' => $expected['amount']]], JSON_THROW_ON_ERROR)];
    }
}
