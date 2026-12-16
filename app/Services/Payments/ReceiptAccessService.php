<?php

namespace App\Services\Payments;

use App\Models\PaymentTransaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

class ReceiptAccessService
{
    public function __construct(private TenantPaymentHistoryService $tenants, private LandlordPaymentHistoryService $landlords,
        private ReceiptDataService $data) {}

    /** Authorization precedes preparation/rendering. Unknown or conflicting historical ownership fails closed. */
    public function findAuthorized(User $actor, int $transactionId): ?PaymentTransaction
    {
        return $this->authorizedTransactions($actor, [$transactionId])->first();
    }

    /** @param list<int> $transactionIds
     * @return Collection<int, PaymentTransaction>
     */
    private function authorizedTransactions(User $actor, array $transactionIds): Collection
    {
        if ($actor->account_status !== 'active' || ! $actor->hasVerifiedEmail() || ! in_array($actor->role, ['tenant', 'landlord'], true)) {
            return new Collection;
        }
        $history = $actor->role === 'tenant' ? $this->tenants : $this->landlords;
        $query = $history->owned($actor)->whereIn('payment_transactions.id', array_slice($transactionIds, 0, 100));
        if ($actor->role === 'tenant') {
            return $query->get();
        }

        return $query->with('rentalBill.rental')->get()->filter(function (PaymentTransaction $transaction) use ($actor): bool {
            $rental = $transaction->rentalBill->rental;
            if (! $rental->customer_accepted_at || (int) $rental->landlord_id !== (int) $actor->id) {
                return false;
            }
            foreach ([$rental->agreement_snapshot['landlord']['id'] ?? null, $transaction->allocation_snapshot['landlord_id'] ?? null] as $recordedOwner) {
                if ($recordedOwner !== null && (string) $recordedOwner !== (string) $actor->id) {
                    return false;
                }
            }

            return true;
        });
    }

    /** Bounded, request-scoped batch check; no PDF generation or external verification.
     * @param  list<int>  $transactionIds
     * @return array<int, string> Transaction ID => stable receipt reference.
     */
    public function availableReferences(User $actor, array $transactionIds): array
    {
        $authorized = $this->authorizedTransactions($actor, $transactionIds)->modelKeys();

        return $authorized === [] ? [] : $this->data->availableReferences($authorized);
    }

    /** Download endpoints still repeat mandatory authorization and eligibility checks. */
    public function canDownload(User $actor, int $transactionId): bool
    {
        return isset($this->availableReferences($actor, [$transactionId])[$transactionId]);
    }
}
