<?php

namespace App\Services\Payments;

use App\Exceptions\PaymentTransactionException;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Models\ProviderPayment;
use App\Models\Rental;
use App\Models\RentalPaymentSchedule;
use App\Services\RentalBillSummaryService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PaymentReconciliationService
{
    public function __construct(private MoneyConverter $money, private RentalBillSummaryService $bills) {}

    public function recordUnconfirmed(PaymentTransaction $attempt, string $reason): void
    {
        $this->apply($attempt, [], 'unavailable');
    }

    /** Only PaymentVerificationService supplies these normalized provider entries, never request data.
     * @param  list<array<string, mixed>>  $entries
     */
    public function apply(PaymentTransaction $snapshot, array $entries, string $disposition): string
    {
        try {
            return DB::transaction(function () use ($snapshot, $entries, $disposition): string {
                $rental = Rental::whereKey($snapshot->rentalBill->rental_id)->lockForUpdate()->firstOrFail();
                $bill = RentalPaymentSchedule::whereKey($snapshot->rental_bill_id)->where('rental_id', $rental->id)->lockForUpdate()->firstOrFail();
                $attempt = PaymentTransaction::whereKey($snapshot->id)->lockForUpdate()->firstOrFail();
                foreach (['rental_bill_id', 'payer_id', 'transaction_reference', 'provider', 'environment', 'currency', 'amount_minor', 'provider_bill_code', 'allocation_snapshot'] as $field) {
                    if ($attempt->$field !== $snapshot->$field) {
                        throw new PaymentTransactionException('verification_target_changed');
                    }
                }
                if ($attempt->provider !== 'toyyibpay' || $attempt->environment !== 'sandbox' || $attempt->currency !== 'MYR'
                    || (int) $attempt->payer_id !== (int) $rental->customer_id || $rental->customer_accepted_at === null || $rental->activated_at === null
                    || $bill->currency !== 'MYR' || $this->money->toMinor($bill->amount_due) !== $attempt->amount_minor) {
                    throw new PaymentTransactionException('local_obligation_mismatch');
                }
                $saved = [];
                foreach ($entries as $entry) {
                    $record = ProviderPayment::where('provider', 'toyyibpay')->where('environment', 'sandbox')->where('provider_bill_code', $attempt->provider_bill_code)
                        ->where('provider_reference', $entry['provider_reference'])->lockForUpdate()->first();
                    if ($record && $record->payment_transaction_id !== $attempt->id) {
                        throw new PaymentTransactionException('provider_identity_conflict');
                    }
                    if ($record && $record->provider_status === '1') {
                        if ($record->amount_minor !== $entry['amount_minor'] || $record->reference_matches !== $entry['reference_matches'] || $record->channel !== $entry['channel']) {
                            $record->review_reason = 'contradictory_evidence';
                            $record->save();
                            $disposition = 'mismatched';
                        }
                        $saved[] = $record;

                        continue;
                    }
                    $record ??= new ProviderPayment;
                    $reason = $entry['review_reason'] ?? ($disposition === 'ambiguous' ? 'duplicate_success_review' : ($disposition === 'mismatched' ? 'verification_mismatch' : null));
                    $record->forceFill($entry + ['payment_transaction_id' => $attempt->id, 'provider' => 'toyyibpay', 'environment' => 'sandbox', 'provider_bill_code' => $attempt->provider_bill_code]);
                    $record->review_reason = $reason;
                    $record->save();
                    $saved[] = $record;
                }
                if ($attempt->status === 'successful') {
                    $extra = false;
                    foreach ($saved as $record) {
                        if ($record->provider_status === '1' && $record->provider_reference !== $attempt->provider_transaction_id) {
                            $record->review_reason = 'duplicate_payment_review';
                            $record->save();
                            $extra = true;
                        }
                    }

                    if (! $extra && $attempt->failure_code === 'termination_credit_review' && ! in_array($disposition, ['mismatched', 'ambiguous'], true)) {
                        return 'termination_credit_review';
                    }

                    return $extra ? 'duplicate_payment_review' : (in_array($disposition, ['mismatched', 'ambiguous'], true) ? 'mismatched' : 'already_verified');
                }
                $eligible = array_values(array_filter($saved, static fn (ProviderPayment $record): bool => $record->provider_status === '1' && $record->reference_matches && $record->amount_minor === $attempt->amount_minor && $record->channel === 'FPX B2C' && $record->review_reason === null));
                if ($disposition !== 'verified' || count($eligible) !== 1 || $bill->status === 'cancelled') {
                    $attempt->forceFill(['status' => 'verification_required', 'failure_code' => 'verification_'.$disposition])->save();

                    return $disposition === 'verified' ? 'mismatched' : $disposition;
                }
                $evidence = $eligible[0];
                $creditKey = hash('sha256', $attempt->provider.'|'.$attempt->environment.'|'.$evidence->provider_reference);
                $previousReferenceCredit = Payment::where('verification_credit_key', $creditKey)->lockForUpdate()->first();
                if ($previousReferenceCredit !== null && (int) $previousReferenceCredit->rental_payment_schedule_id !== $bill->id) {
                    $evidence->review_reason = 'provider_reference_reuse';
                    $evidence->save();
                    $attempt->forceFill(['status' => 'verification_required', 'failure_code' => 'provider_reference_reuse'])->save();

                    return 'mismatched';
                }
                $claimsAvailable = Schema::hasColumn('provider_payments', 'recognition_key');
                $previousClaim = $claimsAvailable ? ProviderPayment::where('recognition_key', $creditKey)->lockForUpdate()->first() : null;
                if ($previousClaim && $previousClaim->id !== $evidence->id) {
                    $evidence->review_reason = 'provider_reference_reuse';
                    $evidence->save();
                    $attempt->forceFill(['status' => 'verification_required', 'failure_code' => 'provider_reference_reuse'])->save();

                    return 'mismatched';
                }
                $credit = Payment::where('rental_payment_schedule_id', $bill->id)->lockForUpdate()->first();
                if ($credit !== null) {
                    $evidence->review_reason = 'duplicate_payment_review';
                    $evidence->save();
                    $attempt->forceFill(['status' => 'successful', 'provider_transaction_id' => $evidence->provider_reference, 'provider_status' => '1', 'verified_at' => now(), 'paid_at' => now(), 'failure_code' => 'duplicate_payment_review'])->save();

                    return 'duplicate_payment_review';
                }
                if ($rental->excludesRentalPeriod($bill->period_start->toDateString())) {
                    $evidence->forceFill(['recognition_key' => $creditKey]);
                    $evidence->review_reason = 'termination_credit_review';
                    $evidence->save();
                    $attempt->forceFill(['status' => 'successful', 'provider_transaction_id' => $evidence->provider_reference,
                        'provider_status' => '1', 'verified_at' => now(), 'paid_at' => now(), 'failure_code' => 'termination_credit_review'])->save();

                    return 'termination_credit_review';
                }
                $summary = $this->bills->summarize($rental);
                if ($bill->status === 'paid' || $bill->paid_at !== null || ($summary['bills'][$bill->id]['confirmed'] ?? '0.00') !== '0.00') {
                    $evidence->review_reason = 'existing_settlement_review';
                    $evidence->save();
                    $attempt->forceFill(['status' => 'verification_required', 'failure_code' => 'existing_settlement_review'])->save();

                    return 'mismatched';
                }
                if ($claimsAvailable) {
                    $evidence->forceFill(['recognition_key' => $creditKey])->save();
                }
                $now = now();
                $amount = $this->money->toMajor($attempt->amount_minor);
                $values = ['rental_id' => $rental->id, 'user_id' => $attempt->payer_id, 'payment_reference' => $attempt->transaction_reference,
                    'payment_type' => 'monthly_rent', 'amount' => $amount, 'rental_amount' => $amount, 'platform_fee' => '0.00', 'service_fee' => '0.00', 'total_amount' => $amount,
                    'currency' => 'MYR', 'billing_period_start' => $bill->period_start->toDateString(), 'billing_period_end' => $bill->period_end->toDateString(), 'due_date' => $bill->due_date->toDateString(),
                    'status' => 'paid', 'payment_status' => 'paid', 'payment_method' => 'FPX', 'gateway' => 'toyyibpay', 'payment_gateway' => 'toyyibpay', 'gateway_order_id' => $attempt->transaction_reference,
                    'paid_at' => $now, 'rental_payment_schedule_id' => $bill->id, 'verified_provider_payment_id' => $evidence->id, 'verification_credit_key' => $creditKey];
                $payment = new Payment;
                $payment->forceFill(array_intersect_key($values, array_flip(Schema::getColumnListing('payments'))))->save();
                $attempt->forceFill(['status' => 'successful', 'provider_transaction_id' => $evidence->provider_reference, 'provider_status' => '1', 'verified_at' => $now, 'paid_at' => $now, 'failure_code' => null])->save();
                if ($attempt->allocation_snapshot !== null && $attempt->allocation_recognized_at === null) {
                    $attempt->forceFill(['allocation_recognized_at' => $now])->save();
                }
                $bill->forceFill(['status' => 'paid', 'paid_at' => $now])->save();

                return 'verified';
            }, 3);
        } catch (QueryException) {
            try {
                PaymentTransaction::whereKey($snapshot->id)->whereIn('status', PaymentTransaction::UNRESOLVED)->update(['status' => 'verification_required', 'failure_code' => 'reconciliation_database_failure']);
            } catch (QueryException) {
                // The callback still returns a failure; no durable handling is acknowledged during a database outage.
            }
            throw new PaymentTransactionException('reconciliation_database_failure');
        }
    }
}
