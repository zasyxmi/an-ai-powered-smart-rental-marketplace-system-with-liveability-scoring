<?php

namespace App\Models;

use App\Services\ProfilePhotoService;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password', 'phone'])]
#[Hidden(['password', 'remember_token', 'profile_photo_path', 'session_epoch'])]
class User extends Authenticatable implements MustVerifyEmail
{
    public const ROLE_ADMIN = 'admin';

    public const ROLE_LANDLORD = 'landlord';

    public const ROLE_TENANT = 'tenant';

    public const MARKETPLACE_ROLES = [self::ROLE_TENANT, self::ROLE_LANDLORD];

    public const ROLES = [self::ROLE_TENANT, self::ROLE_LANDLORD, self::ROLE_ADMIN];

    public function scopeMarketplaceAccounts(Builder $query): Builder
    {
        return $query->whereIn('role', self::MARKETPLACE_ROLES);
    }

    public function scopeMatchingAccountSearch(Builder $query, string $term): Builder
    {
        $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $phone = preg_match('/\A\+?[0-9() .-]+\z/', $term) ? preg_replace('/[^+0-9]/', '', $term) : '';

        return $query->where(function (Builder $search) use ($pattern, $phone): void {
            $search->whereRaw("name LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("email LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("phone LIKE ? ESCAPE '!'", [$pattern]);
            if (strlen(ltrim($phone, '+')) >= 2) {
                $search->orWhereLike('phone', '%'.$phone.'%');
            }
        });
    }

    public function isMarketplaceAccount(): bool
    {
        return in_array($this->role, self::MARKETPLACE_ROLES, true);
    }

    public function profilePhotoUrl(): ?string
    {
        if (! app(ProfilePhotoService::class)->ownedPath($this->id, $this->getAttribute('profile_photo_path'))) {
            return null;
        }
        $role = auth()->user()?->role;

        return in_array($role, ['tenant', 'landlord'], true) ? route($role.'.profile.photo.show', $this) : null;
    }

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    public function tenantProfile(): HasOne
    {
        return $this->hasOne(TenantProfile::class, 'user_id');
    }

    public function paymentTransactions(): HasMany
    {
        return $this->hasMany(PaymentTransaction::class, 'payer_id');
    }

    public function landlordProfile(): HasOne
    {
        return $this->hasOne(LandlordProfile::class, 'user_id');
    }

    public function otpVerifications(): HasMany
    {
        return $this->hasMany(OtpVerification::class, 'user_id');
    }

    public function propertyViews(): HasMany
    {
        return $this->hasMany(PropertyView::class, 'user_id');
    }

    public function reviewedRentalApplications(): HasMany
    {
        return $this->hasMany(RentalApplication::class, 'reviewed_by');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'user_id');
    }

    public function chatMessages(): HasMany
    {
        return $this->hasMany(ChatMessage::class, 'sender_id');
    }

    public function listingReports(): HasMany
    {
        return $this->hasMany(ListingReport::class, 'reporter_id');
    }

    public function reviewedListingReports(): HasMany
    {
        return $this->hasMany(ListingReport::class, 'reviewed_by');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }
}
