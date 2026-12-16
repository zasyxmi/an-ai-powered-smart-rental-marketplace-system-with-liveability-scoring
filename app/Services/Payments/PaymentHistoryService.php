<?php

namespace App\Services\Payments;

use App\Models\PaymentTransaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

abstract class PaymentHistoryService
{
    public const LABELS = ['initiated' => 'Initiated', 'pending' => 'Pending', 'verification_required' => 'Awaiting verification', 'successful' => 'Successful attempt', 'failed' => 'Failed', 'cancelled' => 'Cancelled'];

    public function __construct(private MoneyConverter $money) {}

    abstract public function owned(User $user): Builder;

    /** Match provider-backed credited evidence, not an attempt label alone. */
    private function credited(): QueryBuilder
    {
        return DB::table('payments as credit')
            ->join('provider_payments as proof', 'proof.id', '=', 'credit.verified_provider_payment_id')
            ->join('rental_payment_schedules as bill', 'bill.id', '=', 'credit.rental_payment_schedule_id')
            ->whereColumn('proof.payment_transaction_id', 'payment_transactions.id')
            ->whereColumn('bill.id', 'payment_transactions.rental_bill_id')
            ->whereColumn('credit.rental_id', 'bill.rental_id')
            ->where('credit.'.(Schema::hasColumn('payments', 'status') ? 'status' : 'payment_status'), 'paid')->whereNotNull('credit.paid_at')
            ->where('payment_transactions.status', 'successful')
            ->where('payment_transactions.provider', 'toyyibpay')->where('payment_transactions.environment', 'sandbox')
            ->where('payment_transactions.currency', 'MYR')->where('bill.currency', 'MYR')
            ->where('proof.provider_status', '1')->where('proof.reference_matches', true)
            ->whereColumn('proof.provider_reference', 'payment_transactions.provider_transaction_id')
            ->whereColumn('proof.provider_bill_code', 'payment_transactions.provider_bill_code')
            ->whereColumn('proof.provider', 'payment_transactions.provider')->whereColumn('proof.environment', 'payment_transactions.environment')
            ->whereColumn('proof.amount_minor', 'payment_transactions.amount_minor')
            ->whereRaw('proof.amount_minor = ROUND(bill.amount_due * 100)');
    }

    /** @return array{verified: string, count: int, awaiting: int} */
    public function summary(User $user): array
    {
        $verified = $this->owned($user)->whereExists($this->credited());

        return ['verified' => $this->money->toMajor((int) (clone $verified)->sum('amount_minor')),
            'count' => $verified->count(),
            'awaiting' => $this->owned($user)->where(fn (Builder $query) => $query->whereIn('status', PaymentTransaction::UNRESOLVED)
                ->orWhere(fn (Builder $query) => $query->where('status', 'successful')->whereNotExists($this->credited())))->count()];
    }

    public function records(User $user): Builder
    {
        return $this->withVerifiedCredit($this->owned($user));
    }

    /** Shared read projection; callers must apply their own ownership scope. */
    public function withVerifiedCredit(Builder $query): Builder
    {
        return $query->select('payment_transactions.*')
            ->selectSub($this->credited()->selectRaw('1')->limit(1), 'credited')->with('rentalBill.rental.property');
    }

    /** @param array<string, mixed> $filters */
    public function filtered(User $user, array $filters): Builder
    {
        $query = $this->records($user);
        if (! empty($filters['property'])) {
            $query->whereHas('rentalBill.rental.rentalApplication', fn (Builder $query) => $query->where('property_id', $filters['property']));
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['reference'])) {
            $query->where('transaction_reference', 'like', '%'.$filters['reference'].'%');
        }
        foreach (['from' => '>=', 'to' => '<='] as $field => $operator) {
            if (! empty($filters[$field])) {
                $boundary = CarbonImmutable::parse($filters[$field], 'Asia/Kuala_Lumpur');
                $boundary = ($field === 'from' ? $boundary->startOfDay() : $boundary->endOfDay())->timezone(config('app.timezone'));
                $query->where(DB::raw('COALESCE(paid_at, initiated_at)'), $operator, $boundary);
            }
        }

        return $query;
    }

    /** @return array<string, mixed> */
    public function present(PaymentTransaction $transaction): array
    {
        $verified = (bool) $transaction->credited;

        return ['verified' => $verified,
            'label' => $verified ? 'Verified successful' : ($transaction->status === 'successful' ? 'Successful attempt - credit requires review' : self::LABELS[$transaction->status]),
            'badge' => $verified ? 'success' : match ($transaction->status) {
                'failed' => 'danger', 'cancelled' => 'secondary', default => 'warning'
            },
            'amount' => $this->money->toMajor($transaction->amount_minor),
            'verified_amount' => $verified ? $this->money->toMajor($transaction->amount_minor) : null,
            'method' => $verified ? 'FPX' : 'Not confirmed',
            'property' => $transaction->rentalBill->rental->agreement_snapshot['property']['title'] ?? $transaction->rentalBill->rental->property?->title ?? 'Property no longer available'];
    }
}
