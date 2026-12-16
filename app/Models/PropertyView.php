<?php

namespace App\Models;

use Database\Factories\PropertyViewFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([])]
class PropertyView extends Model
{
    /** @use HasFactory<PropertyViewFactory> */
    use HasFactory;

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class, 'property_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    protected function casts(): array
    {
        return [
            'property_id' => 'integer',
            'user_id' => 'integer',
            'viewed_at' => 'datetime',
        ];
    }
}
