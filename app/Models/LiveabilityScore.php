<?php

namespace App\Models;

use Database\Factories\LiveabilityScoreFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([])]
class LiveabilityScore extends Model
{
    /** @use HasFactory<LiveabilityScoreFactory> */
    use HasFactory;

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class, 'property_id');
    }

    protected function casts(): array
    {
        return [
            'property_id' => 'integer',
            'overall_score' => 'decimal:2',
            'transport_score' => 'decimal:2',
            'healthcare_score' => 'decimal:2',
            'education_score' => 'decimal:2',
            'shopping_score' => 'decimal:2',
            'safety_score' => 'decimal:2',
            'recreation_score' => 'decimal:2',
            'environment_score' => 'decimal:2',
            'category_scores' => 'array',
            'calculation_details' => 'array',
            'calculated_at' => 'datetime',
        ];
    }
}
