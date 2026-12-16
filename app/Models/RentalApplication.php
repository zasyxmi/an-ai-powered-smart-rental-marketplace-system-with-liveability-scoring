<?php

namespace App\Models;

use App\Services\ApplicationConversationService;
use Database\Factories\RentalApplicationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['move_in_date', 'duration_months', 'requested_slots', 'message', 'preferences'])]
class RentalApplication extends Model
{
    /** @use HasFactory<RentalApplicationFactory> */
    use HasFactory;

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class, 'property_id');
    }

    public function tenantProfile(): BelongsTo
    {
        return $this->belongsTo(TenantProfile::class, 'tenant_profile_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function recordedLandlord(): BelongsTo
    {
        return $this->belongsTo(LandlordProfile::class, 'landlord_profile_id');
    }

    public function rental(): HasOne
    {
        return $this->hasOne(Rental::class, 'rental_application_id');
    }

    public function chatThread(): HasOne
    {
        return $this->hasOne(ChatThread::class, 'rental_application_id');
    }

    protected static function booted(): void
    {
        static::updated(function (RentalApplication $application): void {
            if ($application->wasChanged('status')) {
                app(ApplicationConversationService::class)->closeForApplication($application);
            }
        });

        static::updating(function (RentalApplication $application): void {
            if ($application->getRawOriginal('pricing_snapshot') !== null && $application->isDirty(['pricing_snapshot', 'requested_slots', 'duration_months'])) {
                throw new \LogicException('Submitted application pricing is immutable.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'property_id' => 'integer',
            'tenant_profile_id' => 'integer',
            'move_in_date' => 'date',
            'duration_months' => 'integer',
            'requested_slots' => 'integer',
            'preferences' => 'array',
            'pricing_snapshot' => 'array',
            'preference_match_score' => 'decimal:2',
            'preference_match_details' => 'array',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'reservation_released_at' => 'datetime',
            'reviewed_by' => 'integer',
            'cancelled_at' => 'datetime',
        ];
    }
}
