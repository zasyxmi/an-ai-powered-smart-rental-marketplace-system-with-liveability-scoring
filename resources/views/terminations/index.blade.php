@extends('layouts.app')
@section('title', 'Tenancy termination')
@section('content')
@php
    $role = auth()->user()->role;
    $types = \App\Models\TenancyTermination::TYPES;
    unset($types[$role === 'tenant' ? 'landlord_early' : 'tenant_early']);
    if ($role === 'tenant') {
        unset($types['abandonment']);
    }
@endphp
<header class="mb-4">
    <a href="{{ route($role.'.tenancies.show', $rental) }}">Back to tenancy</a>
    <h1 class="h2 mt-2">Termination and handover</h1>
    <p class="text-secondary mb-0">{{ $rental->agreement_snapshot['property']['title'] ?? $rental->property?->title ?? 'Rental property' }} · Tenancy #{{ $rental->id }}</p>
</header>
<section class="property-panel mb-4">
    <h2 class="h5">Current tenancy</h2>
    <dl class="row mb-0">
        <dt class="col-sm-5">Contract dates</dt><dd class="col-sm-7">{{ $rental->start_date?->toDateString() ?? 'Unavailable' }} to {{ $rental->end_date?->toDateString() ?? 'Unavailable' }}</dd>
        <dt class="col-sm-5">Agreed monthly rent</dt><dd class="col-sm-7">{{ $rental->currency }} {{ $rental->monthly_rent ?? 'Unavailable' }}</dd>
        <dt class="col-sm-5">Agreed occupancy</dt><dd class="col-sm-7">{{ $rental->occupied_slots }}</dd>
        <dt class="col-sm-5">Currently due rental balance</dt><dd class="col-sm-7">RM {{ $balance }}</dd>
        <dt class="col-sm-5">Early departure clause</dt><dd class="col-sm-7">{{ $cap ? 'Recorded contractual cap RM '.app(\App\Services\RentalBillSummaryService::class)->money($cap) : 'No supported chargeable clause on record' }}</dd>
    </dl>
</section>
@if ($available && $eligible && ! $open)
<section class="property-panel mb-4">
    <h2 class="h5">Start a termination proposal</h2>
    <p>Both parties must agree and confirm handover before occupancy changes. Reported abandonment requires manual resolution.</p>
    @if ($errors->any()) <div class="alert alert-danger" role="alert">{{ $errors->first() }}</div> @endif
    <form method="POST" action="{{ route($role.'.terminations.store', $rental) }}" class="row g-3">
        @csrf
        <div class="col-md-6"><label for="termination-type" class="form-label">Reason type</label><select id="termination-type" name="type" class="form-select" required>
            @foreach ($types as $type => $label)<option value="{{ $type }}" @selected(old('type') === $type)>{{ $label }}</option>@endforeach
        </select></div>
        <div class="col-md-6"><label for="requested-date" class="form-label">Requested end or reported date</label><input id="requested-date" name="date" type="date" class="form-control" value="{{ old('date') }}" required>
            <p class="form-text mb-0">For normal expiry, use the contract end date above.</p></div>
        <div class="col-12"><label for="termination-reason" class="form-label">Reason and relevant details</label><textarea id="termination-reason" class="form-control" name="reason" minlength="10" maxlength="1000" required>{{ old('reason') }}</textarea></div>
        @if ($role === 'landlord')
            <div class="col-12"><label for="termination-notice" class="form-label">Notice or communication summary</label><textarea id="termination-notice" class="form-control" name="notice" maxlength="500" aria-describedby="notice-help">{{ old('notice') }}</textarea><p id="notice-help" class="form-text mb-0">Required for reported abandonment. Keep personal identifiers and bank details out of the record.</p></div>
        @endif
        <div class="col-12"><div class="form-check"><input class="form-check-input" id="proposal-terms" type="checkbox" name="agree" value="1" required><label class="form-check-label" for="proposal-terms">I confirm this proposal. It includes no fee or deposit deduction. Existing rent for periods that have begun by the agreed end date remains due in full.</label></div></div>
        <div class="col-12"><button type="submit" class="btn btn-primary">Submit proposal</button></div>
    </form>
</section>
@endif
<section class="property-panel">
    <h2 class="h5">Termination history</h2>
    @if (! $available)
        <p class="mb-0">Termination records are unavailable until the required migration is applied.</p>
    @else
        @forelse ($records as $record)
            <div class="border-top py-3 d-flex flex-wrap align-items-center justify-content-between gap-2">
                <div><strong>{{ \App\Models\TenancyTermination::TYPES[$record->type] }}</strong><div class="small text-secondary">{{ \App\Models\TenancyTermination::STATUSES[$record->status] }} · {{ $record->created_at->setTimezone('Asia/Kuala_Lumpur')->format('d M Y') }}</div></div>
                <a class="btn btn-outline-secondary" href="{{ route($role.'.terminations.show', [$rental, $record]) }}">View proposal #{{ $record->id }}</a>
            </div>
        @empty
            <p class="mb-0">No termination requests are recorded for this tenancy.</p>
        @endforelse
        {{ $records->links('pagination::bootstrap-5') }}
    @endif
</section>
@endsection
