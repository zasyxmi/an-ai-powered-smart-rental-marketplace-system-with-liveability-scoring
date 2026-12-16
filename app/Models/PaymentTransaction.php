<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentTransaction extends Model
{
    use HasFactory;

    public const STATUSES = ['initiated', 'pending', 'verification_required', 'successful', 'failed', 'cancelled'];

    public const UNRESOLVED = ['initiated', 'pending', 'verification_required'];

    protected $guarded = ['*'];

    protected $hidden = ['payer_id', 'provider_bill_code', 'provider_transaction_id', 'provider_status', 'failure_code', 'unresolved_bill_id', 'provider_dispatched_at', 'allocation_snapshot', 'allocation_recognized_at'];

    public function rentalBill(): BelongsTo
    {
        return $this->belongsTo(RentalPaymentSchedule::class, 'rental_bill_id');
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'payer_id');
    }

    public function scopeUnresolved(Builder $query): void
    {
        $query->whereIn('status', self::UNRESOLVED);
    }

    protected static function booted(): void
    {
        static::updating(function (PaymentTransaction $transaction): void {
            if ($transaction->isDirty('allocation_snapshot')) {
                throw new \LogicException('Financial allocation snapshots cannot be changed or backfilled.');
            }
            if ($transaction->getRawOriginal('allocation_recognized_at') !== null && $transaction->isDirty('allocation_recognized_at')) {
                throw new \LogicException('Financial recognition cannot be repeated or reverted.');
            }
            if ($transaction->isDirty('allocation_recognized_at') && $transaction->allocation_recognized_at !== null
                && ($transaction->status !== 'successful' || $transaction->allocation_snapshot === null)) {
                throw new \LogicException('Only successful snapshotted allocations may be recognized.');
            }
            if ($transaction->getRawOriginal('provider_bill_code') !== null && $transaction->isDirty('provider_bill_code')) {
                throw new \LogicException('An established provider bill cannot be reassigned.');
            }
            if ($transaction->getRawOriginal('status') === 'successful' && $transaction->isDirty(['status', 'provider_transaction_id', 'verified_at', 'paid_at'])) {
                throw new \LogicException('Verified successful payments cannot be reverted or reassigned.');
            }
            if ($transaction->getRawOriginal('provider_dispatched_at') !== null && $transaction->isDirty('provider_dispatched_at')) {
                throw new \LogicException('A provider dispatch claim cannot be reset.');
            }
            if ($transaction->isDirty(['rental_bill_id', 'payer_id', 'transaction_reference', 'provider', 'environment', 'currency', 'amount_minor', 'payment_source', 'initiated_at'])) {
                throw new \LogicException('Payment attempt ownership and amount snapshots are immutable.');
            }
        });
        static::saving(function (PaymentTransaction $transaction): void {
            $amount = $transaction->getAttributes()['amount_minor'] ?? null;
            if (! in_array($transaction->status, self::STATUSES, true) || (! is_int($amount) && ! is_string($amount))
                || filter_var($amount, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => PHP_INT_MAX]]) === false) {
                throw new \LogicException('Invalid local payment attempt.');
            }
        });
        static::deleting(function (): never {
            throw new \LogicException('Payment attempt audit records cannot be deleted.');
        });
    }

    protected function casts(): array
    {
        return ['rental_bill_id' => 'integer', 'payer_id' => 'integer', 'amount_minor' => 'integer', 'initiated_at' => 'datetime', 'verified_at' => 'datetime', 'paid_at' => 'datetime', 'provider_dispatched_at' => 'datetime', 'allocation_snapshot' => 'array', 'allocation_recognized_at' => 'datetime'];
    }

    /** @return array{reference: string, status: string, amount_minor: int, currency: string} */
    public function safeMetadata(): array
    {
        return ['reference' => $this->transaction_reference, 'status' => $this->status, 'amount_minor' => $this->amount_minor, 'currency' => $this->currency];
    }
}
