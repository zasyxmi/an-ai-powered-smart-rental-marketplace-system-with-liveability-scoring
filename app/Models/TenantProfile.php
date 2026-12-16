<?php

namespace App\Models;

use Database\Factories\TenantProfileFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

#[Fillable(['date_of_birth', 'gender', 'occupation', 'institution', 'bio', 'preferred_budget_min', 'preferred_budget_max', 'preferred_city', 'preferred_move_in_date', 'preferences', 'emergency_contact_name', 'emergency_contact_phone'])]
class TenantProfile extends Model
{
    /** @use HasFactory<TenantProfileFactory> */
    use HasFactory;

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function rentalApplications(): HasMany
    {
        return $this->hasMany(RentalApplication::class, 'tenant_profile_id');
    }

    public function rentals(): HasManyThrough
    {
        return $this->hasManyThrough(Rental::class, RentalApplication::class, 'tenant_profile_id', 'rental_application_id');
    }

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'date_of_birth' => 'date',
            'preferred_budget_min' => 'decimal:2',
            'preferred_budget_max' => 'decimal:2',
            'preferred_move_in_date' => 'date',
            'preferences' => 'array',
        ];
    }
}
