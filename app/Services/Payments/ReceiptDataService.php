<?php

namespace App\Services\Payments;

use App\Exceptions\RentalReceiptException;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Services\RentalBillSummaryService;
use App\Services\TenancyAgreementService;
use Illuminate\Database\Eloquent\Collection;

class ReceiptDataService
{
    public function __construct(private TenantPaymentHistoryService $history, private MoneyConverter $money,
        private RentalBillSummaryService $bills, private TenancyAgreementService $agreements) {}

    /**
     * Internal preparation only. The delivery caller must separately authorize the viewer.
     * No models or gateway metadata are included in the returned template data.
     *
     * @return array{reference: string, transaction_reference: string, paid_at: string, environment: string, status: string, payer: ?string, landlord: ?string, property: ?string, address: ?string, tenancy_reference: string, bill_reference: string, period: string, monthly_rent: ?string, bill_amount: string, requested_amount: string, verified_amount: string, remaining: string, currency: string, method: string, gateway: string, limitations: list<string>}
     *
     * @throws RentalReceiptException
     */
    public function prepare(int $transactionId): array
    {
        $transaction = $this->loadTransactions([$transactionId])->first();
        if (! $transaction) {
            throw new RentalReceiptException('not_eligible');
        }

        return $this->prepareTransaction($transaction);
    }

    /** Internal, bounded UI projection. Authorization belongs to ReceiptAccessService.
     * @param  list<int>  $transactionIds
     * @return array<int, string>
     */
    public function availableReferences(array $transactionIds): array
    {
        $references = [];
        foreach ($this->loadTransactions(array_slice($transactionIds, 0, 100)) as $transaction) {
            try {
                $references[$transaction->id] = $this->prepareTransaction($transaction)['reference'];
            } catch (RentalReceiptException) {
                continue;
            }
        }

        return $references;
    }

    /** @param list<int> $transactionIds
     * @return Collection<int, PaymentTransaction>
     */
    private function loadTransactions(array $transactionIds): Collection
    {
        return $this->history->withVerifiedCredit(PaymentTransaction::whereIn('id', $transactionIds)
            ->whereHas('rentalBill.rental', fn ($query) => $query->whereColumn('rentals.customer_id', 'payment_transactions.payer_id')))
            ->with(['payer:id', 'rentalBill.rental.paymentSchedules', 'rentalBill.rental.payments.verifiedProviderPayment.paymentTransaction'])->get();
    }

    /** Same eligibility and data preparation for downloads and batch UI checks.
     * @return array<string, mixed>
     */
    private function prepareTransaction(PaymentTransaction $transaction): array
    {
        if (! $transaction->payer || ! $transaction->credited || ! $transaction->verified_at || ! $transaction->paid_at
            || $transaction->amount_minor < 1 || $transaction->environment !== 'sandbox'
            || preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/', $transaction->transaction_reference) !== 1) {
            throw new RentalReceiptException('not_eligible');
        }
        $credit = $transaction->rentalBill->rental->payments->first(fn (Payment $payment) => (int) $payment->rental_payment_schedule_id === $transaction->rental_bill_id
            && $payment->verifiedProviderPayment?->payment_transaction_id === $transaction->id);
        $proof = $credit?->verifiedProviderPayment;
        if (! $credit || ! $proof || $proof->review_reason !== null || $proof->channel !== 'FPX B2C') {
            throw new RentalReceiptException('inconsistent_payment');
        }
        try {
            $recorded = $credit->getAttributes();
            if (isset($recorded['currency']) && $recorded['currency'] !== $transaction->currency) {
                throw new RentalReceiptException('inconsistent_payment');
            }
            if ($this->money->toMinor((string) ($recorded['amount'] ?? $recorded['rental_amount'] ?? '')) !== $proof->amount_minor
                || $this->money->toMinor((string) ($recorded['total_amount'] ?? '')) !== $proof->amount_minor
                || $this->money->toMinor((string) ($recorded['refunded_amount'] ?? '0.00')) !== 0) {
                throw new RentalReceiptException('inconsistent_payment');
            }
            $bill = $transaction->rentalBill;
            $rental = $bill->rental;
            if (! $bill->period_start || ! $bill->period_end || $bill->period_end->lt($bill->period_start) || ! $credit->paid_at) {
                throw new RentalReceiptException('missing_rental_information');
            }
            $snapshot = $rental->agreement_snapshot ?? [];
            if ($snapshot && ! hash_equals($rental->agreement_hash ?? '', $this->agreements->hash($snapshot))) {
                throw new RentalReceiptException('snapshot_integrity_failure');
            }
            if (isset($snapshot['customer']['id']) && (int) $snapshot['customer']['id'] !== $transaction->payer_id) {
                throw new RentalReceiptException('inconsistent_payment');
            }
            $summary = $this->bills->summarize($rental);
            $row = $summary['bills'][$bill->id];
            if ($this->money->toMinor($row['confirmed']) < $proof->amount_minor) {
                throw new RentalReceiptException('inconsistent_payment');
            }
            $text = static fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? $value : null;
            $address = array_filter(array_map($text, array_map(fn ($key) => $snapshot['property'][$key] ?? null, ['address', 'postcode', 'city', 'state'])));
            $names = ['payer' => $text($snapshot['customer']['name'] ?? null), 'landlord' => $text($snapshot['landlord']['name'] ?? null),
                'property' => $text($snapshot['property']['title'] ?? null), 'address' => $address ? implode(', ', $address) : null];
            $limitations = [];
            if (in_array(null, $names, true)) {
                $limitations[] = 'Some historical party or property details were not recorded in the agreement snapshot. Current account and listing details have not been substituted.';
            }
            $monthly = $snapshot['terms']['monthly_rent'] ?? $rental->monthly_rent;
            $monthly = $monthly !== null ? $this->money->toMajor($this->money->toMinor((string) $monthly)) : null;

            return ['reference' => 'RCP-'.$transaction->transaction_reference, 'transaction_reference' => $transaction->transaction_reference,
                'paid_at' => $credit->paid_at->timezone('Asia/Kuala_Lumpur')->format('d M Y, H:i').' (Malaysia time)',
                'environment' => $transaction->environment, 'status' => 'Independently verified',
                ...$names, 'tenancy_reference' => $text($rental->agreement_reference) ?? 'Tenancy #'.$rental->id,
                'bill_reference' => $rental->id.'-'.$bill->billing_sequence,
                'period' => $bill->period_start->format('d M Y').' - '.$bill->period_end->format('d M Y'),
                'monthly_rent' => $monthly, 'bill_amount' => $this->money->toMajor($this->money->toMinor($bill->amount_due)),
                'requested_amount' => $this->money->toMajor($transaction->amount_minor), 'verified_amount' => $this->money->toMajor($proof->amount_minor),
                'remaining' => $row['remaining'], 'currency' => $transaction->currency, 'method' => 'FPX B2C', 'gateway' => 'ToyyibPay', 'limitations' => $limitations];
        } catch (\InvalidArgumentException|\UnexpectedValueException|\JsonException) {
            throw new RentalReceiptException('inconsistent_payment');
        }
    }
}
