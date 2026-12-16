<?php

namespace App\Models;

use Database\Factories\PropertyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['title', 'description', 'property_type', 'address', 'city', 'state', 'postcode', 'latitude', 'longitude', 'monthly_rent', 'pricing_type', 'deposit_amount', 'bedrooms', 'bathrooms', 'floor_area_sqft', 'furnishing', 'amenities', 'available_from', 'total_slots'])]
class Property extends Model
{
    public const OWNER_STATUSES = ['active', 'inactive', 'archived'];

    public const OCCUPANCY_STATUSES = ['active', 'full'];

    public const TYPES = ['room', 'apartment', 'condominium', 'terrace', 'studio', 'house'];

    protected static function booted(): void
    {
        static::updating(function (Property $property): void {
            if ($property->isDirty(['latitude', 'longitude'])) {
                $property->liveability_score = null;
            }
        });
        static::updated(function (Property $property): void {
            if ($property->wasChanged(['latitude', 'longitude'])) {
                $property->nearbyFacilities()->update(['distance_meters' => null]);
                $property->unsetRelation('nearbyFacilities');
                $property->unsetRelation('officialNearbyFacilities');
                $property->liveabilityScoreRecord()->update(['calculated_at' => null]);
                $property->unsetRelation('liveabilityScoreRecord');
            }
        });
    }

    #[Scope]
    protected function publiclyListed(Builder $query): Builder
    {
        return $query->whereNull('moderation_hidden_at')->where('status', 'active')->whereRaw('total_slots > occupied_slots + reserved_slots')->whereHas('landlordProfile.user', function (Builder $owner): void {
            $owner->where('role', 'landlord')->where('account_status', 'active')->whereNotNull('email_verified_at');
        });
    }

    public function isModerationHidden(): bool
    {
        return $this->moderation_hidden_at !== null;
    }

    public function moderationVersion(): string
    {
        return hash('sha256', $this->id.'|'.$this->moderation_revision);
    }

    /** @use HasFactory<PropertyFactory> */
    use HasFactory;

    public function landlordProfile(): BelongsTo
    {
        return $this->belongsTo(LandlordProfile::class, 'landlord_profile_id');
    }

    public function rules(): HasOne
    {
        return $this->hasOne(PropertyRule::class, 'property_id');
    }

    public function images(): HasMany
    {
        return $this->hasMany(PropertyImage::class, 'property_id');
    }

    public function liveabilityScoreRecord(): HasOne
    {
        return $this->hasOne(LiveabilityScore::class, 'property_id');
    }

    public function nearbyFacilities(): HasMany
    {
        return $this->hasMany(NearbyFacility::class, 'property_id');
    }

    public function officialNearbyFacilities(): HasMany
    {
        return $this->nearbyFacilities()->whereNotNull('google_place_id');
    }

    public function views(): HasMany
    {
        return $this->hasMany(PropertyView::class, 'property_id');
    }

    public function rentalApplications(): HasMany
    {
        return $this->hasMany(RentalApplication::class, 'property_id');
    }

    public function listingReports(): HasMany
    {
        return $this->hasMany(ListingReport::class, 'property_id');
    }

    public function rentals(): HasManyThrough
    {
        return $this->hasManyThrough(Rental::class, RentalApplication::class, 'property_id', 'rental_application_id');
    }

    protected function casts(): array
    {
        return [
            'landlord_profile_id' => 'integer',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'monthly_rent' => 'decimal:2',
            'platform_fee' => 'decimal:2',
            'deposit_amount' => 'decimal:2',
            'bedrooms' => 'integer',
            'bathrooms' => 'integer',
            'floor_area_sqft' => 'decimal:2',
            'amenities' => 'array',
            'available_from' => 'date',
            'total_slots' => 'integer',
            'occupied_slots' => 'integer',
            'reserved_slots' => 'integer',
            'liveability_score' => 'decimal:2',
            'view_count' => 'integer',
        ];
    }
}
