<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentReminderDelivery extends Model
{
    use HasFactory;

    protected $guarded = ['*'];

    protected $hidden = ['provider_message_id', 'processing_token'];

    public function bill(): BelongsTo
    {
        return $this->belongsTo(RentalPaymentSchedule::class, 'rental_payment_schedule_id');
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_id');
    }

    protected function casts(): array
    {
        return ['attempts' => 'integer', 'recipient_id' => 'integer', 'rental_payment_schedule_id' => 'integer',
            'processing_started_at' => 'datetime', 'send_started_at' => 'datetime', 'accepted_at' => 'datetime'];
    }
}
