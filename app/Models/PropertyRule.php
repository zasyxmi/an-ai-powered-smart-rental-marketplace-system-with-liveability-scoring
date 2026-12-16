<?php

namespace App\Models;

use Database\Factories\PropertyRuleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['preferred_gender', 'preferred_occupation', 'smoking_allowed', 'pets_allowed', 'visitors_allowed', 'cooking_allowed', 'minimum_stay_months', 'additional_rules', 'quiet_environment'])]
class PropertyRule extends Model
{
    /** @use HasFactory<PropertyRuleFactory> */
    use HasFactory;

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class, 'property_id');
    }

    protected function casts(): array
    {
        return [
            'property_id' => 'integer',
            'smoking_allowed' => 'boolean',
            'pets_allowed' => 'boolean',
            'visitors_allowed' => 'boolean',
            'cooking_allowed' => 'boolean',
            'minimum_stay_months' => 'integer',
            'quiet_environment' => 'boolean',
        ];
    }
}
