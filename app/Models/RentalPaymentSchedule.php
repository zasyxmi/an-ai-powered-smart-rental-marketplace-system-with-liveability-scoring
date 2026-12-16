<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Schema;

class RentalPaymentSchedule extends Model
{
    use HasFactory;

    protected $guarded = ['*'];

    public const STATUSES = ['scheduled', 'unpaid', 'paid', 'overdue', 'cancelled'];

    public function scopePayable(Builder $query): void
    {
        $query->whereIn('status', ['scheduled', 'unpaid', 'overdue'])->whereNull('paid_at')->where('amount_due', '>', 0)
            ->inAcceptedTenancyPeriod();
    }

    public function scopeInAcceptedTenancyPeriod(Builder $query): void
    {
        $hasEffectiveDate = Schema::hasColumn('rentals', 'termination_billing_cutoff');
        $query->whereHas('rental', fn ($rental) => $rental->where(function (Builder $states) use ($hasEffectiveDate): void {
            $states->where('status', 'active')->when($hasEffectiveDate, fn (Builder $eligible) => $eligible
                ->orWhere(fn (Builder $ended) => $ended->whereIn('status', ['terminated', 'completed'])
                    ->whereColumn('rental_payment_schedules.period_start', '<=', 'rentals.termination_billing_cutoff')));
        })->whereNotNull('customer_accepted_at')->whereNotNull('activated_at')
            ->whereColumn('rental_payment_schedules.due_date', '>=', 'rentals.start_date'));
    }

    public function rental(): BelongsTo
    {
        return $this->belongsTo(Rental::class);
    }

    public function paymentTransactions(): HasMany
    {
        return $this->hasMany(PaymentTransaction::class, 'rental_bill_id');
    }

    protected static function booted(): void
    {
        static::updating(function (RentalPaymentSchedule $bill): void {
            if ($bill->isDirty(['rental_id', 'amount_due', 'currency', 'billing_sequence', 'period_start', 'period_end', 'due_date']) && $bill->paymentTransactions()->exists()) {
                throw new \LogicException('A rental bill with payment history cannot be reassigned or repriced.');
            }
        });
    }

    protected function casts(): array
    {
        return ['billing_sequence' => 'integer', 'period_start' => 'date', 'period_end' => 'date', 'due_date' => 'date', 'amount_due' => 'decimal:2', 'paid_at' => 'datetime'];
    }
}
