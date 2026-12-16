<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class TenancyTermination extends Model
{
    public const TYPES = [
        'tenant_early' => 'Tenant-requested termination',
        'landlord_early' => 'Landlord-requested termination',
        'mutual' => 'Mutual termination',
        'expiry' => 'Contract expiry',
        'abandonment' => 'Reported abandonment',
    ];

    public const STATUSES = [
        'pending_review' => 'Pending review', 'awaiting_agreement' => 'Awaiting agreement',
        'scheduled' => 'Scheduled', 'awaiting_handover' => 'Awaiting handover', 'on_hold' => 'On hold',
        'rejected' => 'Rejected', 'cancelled' => 'Cancelled', 'completed' => 'Completed',
    ];

    protected function casts(): array
    {
        return [
            'requested_date' => 'immutable_date', 'effective_date' => 'immutable_date', 'handover_date' => 'immutable_date',
            'tenant_accepted_at' => 'immutable_datetime', 'landlord_accepted_at' => 'immutable_datetime',
            'tenant_handover_at' => 'immutable_datetime', 'landlord_handover_at' => 'immutable_datetime',
            'finalized_at' => 'immutable_datetime', 'terms' => 'array', 'settlement' => 'array',
        ];
    }

    public function refundState(): ?string
    {
        return DB::table('tenancy_termination_events')->where('termination_id', $this->id)
            ->whereIn('event', ['refund_report', 'refund_acknowledge'])->latest('id')->value('event');
    }

    public function rental(): BelongsTo
    {
        return $this->belongsTo(Rental::class);
    }
}
