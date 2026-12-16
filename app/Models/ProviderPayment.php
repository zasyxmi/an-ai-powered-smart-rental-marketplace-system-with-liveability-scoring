<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProviderPayment extends Model
{
    use HasFactory;

    protected $guarded = ['*'];

    protected $visible = ['id', 'provider_status', 'review_reason'];

    public function paymentTransaction(): BelongsTo
    {
        return $this->belongsTo(PaymentTransaction::class);
    }

    protected function casts(): array
    {
        return ['payment_transaction_id' => 'integer', 'amount_minor' => 'integer', 'reference_matches' => 'boolean', 'allocation_evidence' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(function (ProviderPayment $payment): void {
            if ($payment->getRawOriginal('recognition_key') !== null && $payment->isDirty('recognition_key')) {
                throw new \LogicException('A verified provider recognition claim is immutable.');
            }
            if ($payment->isDirty(['payment_transaction_id', 'provider', 'environment', 'provider_bill_code', 'provider_reference'])) {
                throw new \LogicException('Provider evidence identity cannot be reassigned.');
            }
        });
        static::deleting(static function (): never {
            throw new \LogicException('Financial evidence must be retained.');
        });
    }
}
