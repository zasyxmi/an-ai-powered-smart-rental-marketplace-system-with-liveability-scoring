<?php

namespace App\Models;

use Database\Factories\NearbyFacilityFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([])]
class NearbyFacility extends Model
{
    /** @use HasFactory<NearbyFacilityFactory> */
    use HasFactory;

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class, 'property_id');
    }

    protected function casts(): array
    {
        return [
            'property_id' => 'integer',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'distance_meters' => 'decimal:2',
            'travel_time_minutes' => 'integer',
        ];
    }
}
