<?php

namespace App\Services\Payments;

use App\Contracts\Payments\PaymentGatewayInterface;
use App\Exceptions\PaymentTransactionException;
use App\Models\PaymentTransaction;
use InvalidArgumentException;

class PaymentVerificationService
{
    public function __construct(private PaymentGatewayInterface $gateway, private MoneyConverter $money, private PaymentReconciliationService $reconciliation) {}

    /** @return array{status: string, evidence_count: int, reason: ?string} */
    public function verify(int $id, bool $apply = false): array
    {
        $attempt = PaymentTransaction::findOrFail($id);
        $attempt->load('rentalBill');
        try {
            $rows = $this->gateway->getBillTransactions($attempt);
        } catch (PaymentTransactionException $exception) {
            if ($apply) {
                $this->reconciliation->recordUnconfirmed($attempt, $exception->classification);
            }

            return ['status' => 'unavailable', 'evidence_count' => 0, 'reason' => $exception->classification];
        }
        $entries = [];
        $issues = [];
        foreach ($rows as $row) {
            $status = is_int($row['billpaymentStatus'] ?? null) || is_string($row['billpaymentStatus'] ?? null) ? (string) $row['billpaymentStatus'] : '';
            if (! in_array($status, ['1', '2', '3', '4'], true)) {
                $issues[] = 'unknown_provider_status';

                continue;
            }
            $reference = $row['billpaymentInvoiceNo'] ?? null;
            if (! is_string($reference) || ! preg_match('/\A[A-Za-z0-9_-]{1,191}\z/', $reference)
                || str_contains($reference, (string) config('payment.toyyibpay.secret_key'))) {
                if ($status === '1') {
                    $issues[] = 'missing_provider_identity';
                }

                continue;
            }
            try {
                $amount = $this->money->toMinor($row['billpaymentAmount'] ?? null);
            } catch (InvalidArgumentException) {
                $amount = null;
            }
            $matches = is_string($row['billExternalReferenceNo'] ?? null) && hash_equals($attempt->transaction_reference, $row['billExternalReferenceNo']);
            $channel = in_array($row['billpaymentChannel'] ?? null, ['FPX B2C', 'FPX B2B1', 'Credit Card', 'E-Wallet', 'DuitNow QR'], true) ? $row['billpaymentChannel'] : null;
            $reason = match (true) {
                ! $matches => 'external_reference_mismatch',
                $amount === null || $amount !== $attempt->amount_minor => 'amount_mismatch',
                $channel !== 'FPX B2C' => 'unsupported_channel',
                isset($row['currency']) && $row['currency'] !== 'MYR' => 'currency_mismatch',
                default => null,
            };
            if ($status === '1' && $reason !== null) {
                $issues[] = $reason;
            }
            $entry = ['provider_reference' => $reference, 'provider_status' => $status, 'amount_minor' => $amount, 'reference_matches' => $matches, 'channel' => $channel, 'review_reason' => $reason,
                'allocation_evidence' => $this->allocationEvidence($row, $attempt->allocation_snapshot)];
            if (isset($entries[$reference])) {
                $issues[] = $entries[$reference] !== $entry ? 'contradictory_provider_identity' : 'duplicate_provider_identity';
            }
            $entries[$reference] = $entry;
        }
        $successes = array_filter($entries, static fn ($entry): bool => $entry['provider_status'] === '1' && $entry['review_reason'] === null);
        $status = match (true) {
            $issues !== [] => 'mismatched',
            count($successes) > 1 => 'ambiguous',
            count($successes) === 1 => 'verified',
            $rows === [] => 'unconfirmed',
            default => 'pending',
        };
        if ($apply) {
            $status = $this->reconciliation->apply($attempt, array_values($entries), $status);
        }

        return ['status' => $status, 'evidence_count' => count($entries), 'reason' => $issues[0] ?? (in_array($status, ['verified', 'already_verified'], true) ? null : $status)];
    }

    /** @param array<string, mixed> $row @param array<string, mixed>|null $snapshot @return array<string, mixed> */
    private function allocationEvidence(array $row, ?array $snapshot): array
    {
        try {
            $charge = $this->money->toMinor($row['transactionCharge'] ?? null);
        } catch (InvalidArgumentException) {
            $charge = null;
        }
        $flag = match ($row['billSplitPayment'] ?? null) {
            '0', 0 => false, '1', 1 => true, default => null
        };
        $matches = null;
        if ($flag === false) {
            $matches = ! ($snapshot['split_requested'] ?? false);
        }
        if ($flag === true && ! ($snapshot['split_requested'] ?? false)) {
            $matches = false;
        }
        if (($snapshot['split_requested'] ?? false) && $flag === true) {
            $raw = $row['billSplitPaymentArgs'] ?? null;
            $args = is_string($raw) && strlen($raw) <= 4096 ? json_decode($raw, true, 8) : null;
            $expected = $snapshot['split'];
            $matches = is_array($args) && array_is_list($args) && count($args) === 1 && is_array($args[0])
                && ($args[0]['id'] ?? null) === $expected['recipient'] && ($args[0]['amount'] ?? null) === $expected['amount'];
        }

        return ['split_returned' => $flag, 'split_matches_snapshot' => $matches,
            'gateway_charge_minor' => $charge, 'charge_on' => in_array($row['chargeOn'] ?? null, ['Amount', 'Prepaid'], true) ? $row['chargeOn'] : null,
            'provider_settlement_reported' => match ($row['billpaymentSettlement'] ?? null) {
                'Settlement Done' => true, null, '' => null, default => false
            },
            'recipient_settlement_status' => 'not_verified'];
    }
}
