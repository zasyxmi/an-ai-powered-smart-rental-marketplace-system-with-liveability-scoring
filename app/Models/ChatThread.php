<?php

namespace App\Models;

use Database\Factories\ChatThreadFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;

#[Fillable([])]
class ChatThread extends Model
{
    /** @use HasFactory<ChatThreadFactory> */
    use HasFactory;

    public function rentalApplication(): BelongsTo
    {
        return $this->belongsTo(RentalApplication::class, 'rental_application_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(ChatMessage::class, 'chat_thread_id');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'tenant_id');
    }

    public function landlord(): BelongsTo
    {
        return $this->belongsTo(User::class, 'landlord_id');
    }

    public function hasActiveBroadcastParticipants(): bool
    {
        if ($this->tenant_id < 1 || $this->landlord_id < 1 || $this->tenant_id === $this->landlord_id || $this->property_id < 1) {
            return false;
        }

        $roles = User::query()->whereKey([$this->tenant_id, $this->landlord_id])
            ->where('account_status', 'active')->whereNotNull('email_verified_at')->pluck('role', 'id');

        return $roles->get($this->tenant_id) === User::ROLE_TENANT && $roles->get($this->landlord_id) === User::ROLE_LANDLORD;
    }

    public function latestMessage(): HasOne
    {
        return $this->hasOne(ChatMessage::class, 'chat_thread_id')->ofMany(['created_at' => 'max', 'id' => 'max']);
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class, 'property_id');
    }

    public function tenantProfile(): HasOneThrough
    {
        return $this->hasOneThrough(TenantProfile::class, RentalApplication::class, 'id', 'id', 'rental_application_id', 'tenant_profile_id');
    }

    protected static function booted(): void
    {
        static::updating(function (ChatThread $thread): void {
            if ($thread->isDirty(['rental_application_id', 'tenant_id', 'landlord_id', 'property_id'])) {
                throw new \LogicException('Conversation participants and application are immutable.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'rental_application_id' => 'integer',
            'tenant_id' => 'integer',
            'landlord_id' => 'integer',
            'property_id' => 'integer',
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
            'last_message_at' => 'datetime',
        ];
    }
}
