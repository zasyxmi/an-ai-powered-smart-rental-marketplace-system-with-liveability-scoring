<?php

namespace App\Models;

use Database\Factories\LandlordProfileFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['company_name', 'bio', 'contact_phone'])]
class LandlordProfile extends Model
{
    /** @use HasFactory<LandlordProfileFactory> */
    use HasFactory;

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function properties(): HasMany
    {
        return $this->hasMany(Property::class, 'landlord_profile_id');
    }

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
        ];
    }
}
