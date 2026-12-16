@php
    $format = static fn ($minor) => $minor === null ? 'Unconfirmed' : 'RM '.app(\App\Services\RentalBillSummaryService::class)->money((int) $minor);
@endphp
<dl class="row mb-0">
    @foreach ([
        'Existing incurred bill balance' => $current['incurred_balance_minor'],
        'Recognized payments on incurred bills' => $current['incurred_credits_minor'],
        ($record->finalized_at ? 'Accepted early termination fee' : 'Proposed early termination fee') => $current['penalty_minor'],
        ($record->finalized_at ? 'Confirmed external deposit held' : 'Proposed external deposit held') => $current['deposit_held_minor'],
        'Deposit offset against fee' => $current['deposit_offset_minor'],
        'Remaining obligations' => $current['remaining_minor'],
        ($record->finalized_at ? 'External deposit refund recorded at finalization' : 'Estimated refundable deposit') => $current['deposit_refund_due_minor'],
        'Prepaid credit on excluded periods' => $current['prepaid_credit_minor'],
        'Late verified Sandbox credit under review' => $current['late_verified_credit_minor'],
    ] as $label => $minor)
        <dt class="col-sm-7">{{ $label }}</dt><dd class="col-sm-5">{{ $format($minor) }}</dd>
    @endforeach
</dl>
<p class="small mb-2">The outstanding bill balance already reflects recognized payments. Deposit offsets apply only to the separately recorded fee. Sandbox amounts are test values.</p>
@if ($current['future_bill_ids'])
    <p class="small mb-2">Bill IDs past the effective end date: {{ implode(', ', $current['future_bill_ids']) }}.
        @if ($record->finalized_at) Cancelled bill IDs: {{ implode(', ', $current['cancelled_bill_ids']) ?: 'None' }}. @endif
    </p>
@endif
@if ($current['manual_review_bill_ids'] || $current['ignored_payment_count'] || $current['unallocated_minor'])
    <p class="small mb-0">Payment evidence requires manual review. Affected bill IDs: {{ implode(', ', $current['manual_review_bill_ids']) ?: 'See related tenancy payments' }}.</p>
@endif
