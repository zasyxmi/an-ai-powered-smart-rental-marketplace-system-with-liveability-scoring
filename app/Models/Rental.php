<?php

namespace App\Models;

use Database\Factories\RentalFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;

#[Fillable([])]
class Rental extends Model
{
    /** @use HasFactory<RentalFactory> */
    use HasFactory;

    public function rentalApplication(): BelongsTo
    {
        return $this->belongsTo(RentalApplication::class, 'rental_application_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'rental_id');
    }

    public function property(): HasOneThrough
    {
        return $this->hasOneThrough(Property::class, RentalApplication::class, 'id', 'id', 'rental_application_id', 'property_id');
    }

    public function tenantProfile(): HasOneThrough
    {
        return $this->hasOneThrough(TenantProfile::class, RentalApplication::class, 'id', 'id', 'rental_application_id', 'tenant_profile_id');
    }

    public function landlord(): BelongsTo
    {
        return $this->belongsTo(User::class, 'landlord_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    public function paymentSchedules(): HasMany
    {
        return $this->hasMany(RentalPaymentSchedule::class)->orderBy('billing_sequence');
    }

    public function coversRentalPeriod(string $periodStart): bool
    {
        return $this->status === 'active' || (in_array($this->status, ['terminated', 'completed'], true)
            && $this->termination_billing_cutoff !== null && $periodStart <= $this->termination_billing_cutoff->toDateString());
    }

    public function excludesRentalPeriod(string $periodStart): bool
    {
        return in_array($this->status, ['terminated', 'completed'], true) && $this->termination_billing_cutoff !== null
            && $periodStart > $this->termination_billing_cutoff->toDateString();
    }

    protected static function booted(): void
    {
        static::updating(function (Rental $rental): void {
            if ($rental->getRawOriginal('agreement_hash') !== null && $rental->isDirty(['agreement_reference', 'agreement_version', 'agreement_snapshot', 'agreement_hash', 'agreement_created_at'])) {
                throw new \LogicException('Agreement snapshots are immutable.');
            }
            if ($rental->getRawOriginal('customer_accepted_at') !== null && $rental->isDirty(['rental_application_id', 'property_id', 'landlord_id', 'customer_id', 'start_date', 'end_date', 'duration_months', 'monthly_rent', 'payment_due_day', 'first_payment_due_date', 'total_contractual_rent', 'currency', 'payment_frequency', 'occupied_slots', 'pricing_snapshot', 'accepted_agreement_hash', 'accepted_agreement_version', 'customer_accepted_at', 'activated_at'])) {
                throw new \LogicException('Accepted tenancy terms are immutable.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'rental_application_id' => 'integer',
            'start_date' => 'date',
            'end_date' => 'date',
            'actual_end_date' => 'date',
            'termination_billing_cutoff' => 'date',
            'occupied_slots' => 'integer',
            'monthly_rent' => 'decimal:2',
            'deposit_amount' => 'decimal:2',
            'service_fee' => 'decimal:2',
            'activated_at' => 'datetime',
            'agreement_snapshot' => 'array',
            'pricing_snapshot' => 'array',
            'agreement_created_at' => 'datetime',
            'declined_at' => 'datetime',
            'customer_accepted_at' => 'datetime',
            'first_payment_due_date' => 'date',
            'duration_months' => 'integer',
            'payment_due_day' => 'integer',
            'total_contractual_rent' => 'decimal:2',
            'terminated_at' => 'datetime',
        ];
    }
}
