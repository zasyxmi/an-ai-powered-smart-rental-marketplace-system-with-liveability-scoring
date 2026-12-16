@php
    $open = $record->active_rental_id && $rental->status === 'active';
    $review = in_array($record->status, ['pending_review', 'awaiting_agreement'], true);
    $awaitingResponse = $review && ! $record->{$role.'_accepted_at'};
    $canRevise = $open && $record->type !== 'abandonment' && ($review || $record->status === 'on_hold');
    $canHandover = $open && in_array($record->status, ['scheduled', 'awaiting_handover'], true)
        && $record->effective_date->toDateString() <= $today && ! $record->{$role.'_handover_at'};
    $canCancel = $open && (int) $record->initiator_id === (int) auth()->id() && ($review || $record->status === 'on_hold');
    $canReport = $record->finalized_at && ($record->settlement['deposit_refund_due_minor'] ?? 0) > 0 && $role === 'landlord' && ! $refund;
    $canAcknowledge = $record->finalized_at && $role === 'tenant' && $refund === 'refund_report';
    $actionUrl = route($role.'.terminations.update', [$rental, $record]);
@endphp
@if ($open || $canReport || $canAcknowledge)
<section class="property-panel mb-4">
    <h2 class="h5">Available actions</h2>
    @if ($open && $awaitingResponse)
        <form action="{{ $actionUrl }}" method="POST" class="mb-3">
            @csrf
            <input type="hidden" name="revision" value="{{ $record->revision }}"><input type="hidden" name="action" value="accept">
            <div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="accept-terms" name="agree" value="1" required><label class="form-check-label" for="accept-terms">I accept this revision, including the effective date, full incurred rental periods, fee and external deposit terms above.</label></div>
            <button type="submit" class="btn btn-primary">Accept proposed terms</button>
        </form>
    @endif
    @if ($canRevise)
        <details class="mb-3"><summary>Propose revised terms</summary>
            <form class="row g-3 mt-1" action="{{ $actionUrl }}" method="POST">
                @csrf
                <input type="hidden" name="action" value="revise"><input type="hidden" name="revision" value="{{ $record->revision }}">
                <div class="col-md-6"><label class="form-label" for="revision-date">Effective end date</label><input id="revision-date" class="form-control" type="date" name="date" value="{{ old('date', $record->effective_date->toDateString()) }}" required></div>
                @if ($role === 'landlord')
                <div class="col-md-6"><label class="form-label" for="revision-fee">Proposed fee (RM)</label><input id="revision-fee" class="form-control" type="number" min="0" step="0.01" max="{{ $money->money($terms['fee_limit_minor']) }}" name="fee" value="{{ old('fee', $money->money($terms['fee_minor'])) }}"></div>
                <div class="col-md-6"><label class="form-label" for="revision-held">External deposit held (RM)</label><input id="revision-held" class="form-control" type="number" min="0" step="0.01" name="held" value="{{ old('held', $terms['deposit_held_minor'] === null ? '' : $money->money($terms['deposit_held_minor'])) }}"></div>
                <div class="col-md-6"><label class="form-label" for="revision-offset">Deposit offset against fee (RM)</label><input id="revision-offset" class="form-control" type="number" min="0" step="0.01" name="deduction" value="{{ old('deduction', $money->money($terms['deposit_penalty_offset_minor'])) }}"></div>
                <div class="col-12"><label class="form-label" for="revision-evidence">Proof of deposit held summary</label><input id="revision-evidence" class="form-control" name="deposit_evidence" maxlength="350" value="{{ old('deposit_evidence', $terms['deposit_evidence']) }}"><p class="form-text mb-0">Use a brief description. Leave bank and identity details out.</p></div>
                @endif
                <div class="col-12"><label class="form-label" for="revision-reason">Reason for changes, reduction or waiver</label><textarea id="revision-reason" class="form-control" name="reason" minlength="10" maxlength="1000" required>{{ old('reason') }}</textarea></div>
                <div class="col-12"><div class="form-check"><input class="form-check-input" id="revision-confirm" type="checkbox" name="agree" value="1" required><label class="form-check-label" for="revision-confirm">I agree to this revision and the full incurred rental periods.</label></div></div>
                <div class="col-12"><button class="btn btn-primary" type="submit">Send revised terms</button></div>
            </form>
        </details>
    @endif
    @if ($canHandover)
        <form action="{{ $actionUrl }}" method="POST" class="mb-3">
            @csrf
            <input type="hidden" name="action" value="handover"><input type="hidden" name="revision" value="{{ $record->revision }}">
            <label class="form-label" for="handover-date">Actual handover date</label>
            <input class="form-control mb-2" id="handover-date" name="date" type="date" min="{{ $record->effective_date->toDateString() }}" max="{{ $today }}" value="{{ $record->handover_date?->toDateString() ?? $today }}" required>
            <div class="form-check mb-2"><input class="form-check-input" id="handover-confirm" type="checkbox" name="agree" value="1" required><label class="form-check-label" for="handover-confirm">I confirm vacant possession, return of keys or access items where applicable, and no continuing tenancy arrangement.</label></div>
            <button class="btn btn-primary" type="submit">Confirm handover</button>
        </form>
    @elseif ($open && $record->status === 'scheduled')
        <p class="mb-3">Handover confirmation opens on the agreed end date.</p>
    @endif
    @if ($ready || $canReport || $canAcknowledge)
        <form action="{{ $actionUrl }}" method="POST" class="mb-3">
            @csrf
            <input type="hidden" name="action" value="{{ $ready ? 'finalize' : ($canReport ? 'refund_report' : 'refund_acknowledge') }}"><input type="hidden" name="revision" value="{{ $record->revision }}">
            @unless ($ready)
                <div class="form-check mb-2"><input class="form-check-input" id="refund-confirm" type="checkbox" name="agree" value="1" required><label class="form-check-label" for="refund-confirm">I confirm the full recorded deposit refund of RM {{ $money->money($record->settlement['deposit_refund_due_minor']) }} was {{ $canReport ? 'sent separately' : 'received' }}.</label></div>
            @endunless
            <button class="btn btn-primary" type="submit">{{ $ready ? 'Finalize tenancy and release slots' : ($canReport ? 'Report external refund' : 'Acknowledge refund receipt') }}</button>
        </form>
    @endif
    @foreach (array_filter(['reject' => $open && $awaitingResponse, 'cancel' => $canCancel, 'hold' => $open && $record->status !== 'on_hold']) as $action => $visible)
        @php($label = ['reject' => 'Decline proposal', 'cancel' => 'Withdraw proposal', 'hold' => 'Put on hold'][$action])
        <details class="mb-2"><summary>{{ $label }}</summary>
            <form action="{{ $actionUrl }}" method="POST" class="mt-2">
                @csrf
                <input type="hidden" name="action" value="{{ $action }}"><input type="hidden" name="revision" value="{{ $record->revision }}">
                <label class="form-label" for="{{ $action }}-reason">Reason</label><textarea class="form-control mb-2" id="{{ $action }}-reason" name="reason" minlength="10" maxlength="1000" required></textarea>
                <button class="btn btn-outline-danger" type="submit">{{ $label }}</button>
            </form>
        </details>
    @endforeach
</section>
@endif
