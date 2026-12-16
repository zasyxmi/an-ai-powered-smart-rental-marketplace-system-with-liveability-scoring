@extends('layouts.admin')
@section('title', $tenancy ? 'Tenancy Details' : 'Application Details')
@section('content')
@php
    $label = $tenancy ? 'Tenancy' : 'Rental Application';
    $snapshot = $tenancy ? ($record->agreement_snapshot ?? []) : [];
    $terms = $snapshot['terms'] ?? [];
    $money = fn ($value, $currency = 'MYR') => is_numeric($value) ? $currency.' '.number_format((float) $value, 2) : 'Unavailable';
    $date = fn ($value) => $value?->timezone('Asia/Kuala_Lumpur')->format('d M Y, H:i') ?? 'Unavailable';
@endphp
<a class="btn btn-outline-secondary mb-3" href="{{ route($tenancy ? 'admin.tenancies.index' : 'admin.applications.index') }}">Back to {{ $tenancy ? 'Tenancies' : 'Applications' }}</a>
<x-admin.page-header :title="$label.' #'.$record->id"/>
<div class="row g-3 mb-4">
    <section class="col-lg-7"><div class="admin-card h-100">
        <h2 class="h5">Overview</h2>
        <p><span class="badge text-bg-light">{{ ucfirst(str_replace('_',' ', $record->status)) }}</span></p>
        @if ($tenancy)
            @if ($days === null)
                <p class="text-secondary">End date unavailable.</p>
            @elseif ($record->status === 'active' && $days < 0)
                <p class="alert alert-warning">Recorded end date has passed. This tenancy remains active.</p>
            @elseif ($record->status === 'active' && $days <= 30)
                <p class="alert alert-info">{{ $days === 0 ? 'Recorded end date reached today.' : $days.' calendar days until the recorded end date.' }}</p>
            @endif
            <?php $facts = ['Recorded start' => $record->start_date?->format('d M Y'), 'Recorded end' => $record->end_date?->format('d M Y'), 'Agreed duration (months)' => $terms['duration_months'] ?? $record->duration_months, 'Recorded occupants' => $snapshot['occupants'] ?? $record->occupied_slots, 'Agreed monthly rent' => $money($terms['monthly_rent'] ?? $record->monthly_rent, $record->currency ?? 'MYR')]; ?>
        @else
            <?php $facts = ['Submitted' => $date($record->submitted_at), 'Requested move-in' => $record->move_in_date?->format('d M Y'), 'Requested months' => $record->duration_months, 'Requested occupants' => $record->requested_slots, 'Recorded requested monthly rent' => $money($record->pricing_snapshot['monthly_rent'] ?? null), 'Decision recorded' => in_array($record->status, ['approved','rejected'], true) ? $date($record->reviewed_at) : null]; ?>
        @endif
        <dl class="row">
            @foreach ($facts as $key => $value)<dt class="col-sm-6">{{ $key }}</dt><dd class="col-sm-6">{{ $value ?? 'Unavailable' }}</dd>@endforeach
        </dl>
        @if ($tenancy && $record->rentalApplication)
            <a href="{{ route('admin.applications.show', $record->rentalApplication->id) }}">View originating application</a>
        @elseif (!$tenancy && $rental)
            <a href="{{ route('admin.tenancies.show', $rental->id) }}">View related tenancy #{{ $rental->id }}</a>
        @elseif (!$tenancy && $record->status === 'approved')
            <p class="mb-0">Awaiting agreement preparation.</p>
        @elseif (!$tenancy && $record->status === 'pending')
            <p class="mb-0">Awaiting landlord decision.</p>
        @endif
    </div></section>
    <section class="col-lg-5"><div class="admin-card h-100">
        <h2 class="h5">Property</h2>
        @if ($property)
            <div class="d-flex flex-wrap align-items-center gap-3 mb-2">
                <img width="88" height="66" class="object-fit-cover rounded" loading="lazy" alt="" src="{{ $property->images->first()?->displayUrl() ?? asset('images/development/room.svg') }}">
                <a class="fw-semibold text-break" href="{{ route('admin.properties.show', $property) }}">{{ $property->title }}</a>
            </div>
            <p class="text-break mb-2">{{ $property->city }}, {{ $property->state }} · {{ ucfirst($property->property_type) }}</p>
            <p class="mb-2">Current listing rent {{ $money($property->monthly_rent) }} {{ $property->pricing_type === 'per_pax' ? 'per person / month' : 'fixed / month' }}</p>
            <p class="mb-0">
                @if ($property->isModerationHidden())<span class="badge text-bg-warning">Hidden by administrator</span>@endif
                <span class="badge text-bg-light">{{ $discoverable ? 'Currently discoverable' : 'Unavailable for discovery' }}</span>
            </p>
        @else <p>Property record unavailable.</p>@endif
    </div></section>
</div>
<div class="row g-3 mb-4">
    @foreach ($people as $role => $entry)
        <section class="col-md-6"><div class="admin-card h-100">
            <h2 class="h5">{{ $role }}</h2>
            @if ($entry['user'])
                <?php $person = $entry['user']; ?>
                <div class="d-flex align-items-center gap-2 mb-2">
                    <span class="profile-avatar" aria-hidden="true">@if($entry['avatar'])<img width="40" height="40" class="rounded-circle object-fit-cover" src="{{ $entry['avatar'] }}" alt="">@else{{ mb_strtoupper(mb_substr(trim($person->name) ?: '?', 0, 1)) }}@endif</span>
                    <a href="{{ $entry['url'] }}" class="fw-semibold text-break">{{ $person->name }}</a>
                </div>
                <p class="mb-1 text-break">{{ $person->email }} @if($person->phone) · {{ $person->phone }} @endif</p>
                <p class="mb-0">{{ ucfirst($person->account_status) }} · {{ $person->hasVerifiedEmail() ? 'Email verified' : 'Email unverified' }}</p>
            @else <p class="mb-0">Current profile unavailable.</p>@endif
        </div></section>
    @endforeach
</div>
@if ($tenancy)
    <section class="admin-card mb-4">
        <h2 class="h5">Digital agreement summary</h2>
        <dl class="row mb-0">
            @foreach ([
                'Agreement reference' => $record->agreement_reference,
                'Acceptance' => $record->customer_accepted_at ? 'Accepted' : ($record->declined_at ? 'Declined' : ($record->agreement_created_at ? 'Awaiting recorded decision' : 'Unrecorded')),
                'Prepared' => $date($record->agreement_created_at), 'Accepted' => $date($record->customer_accepted_at),
                'Recorded tenant name' => $snapshot['customer']['name'] ?? null, 'Recorded landlord name' => $snapshot['landlord']['name'] ?? null,
                'Recorded property name' => $snapshot['property']['title'] ?? null,
                'Agreement start' => $terms['start_date'] ?? null, 'Agreement end' => $terms['end_date'] ?? null,
                'Contractual rent' => $money($terms['total_contractual_rent'] ?? $record->total_contractual_rent, $record->currency ?? 'MYR'),
                'Payment frequency' => $terms['payment_frequency'] ?? null,
                'Payment due day' => $terms['payment_due_day'] ?? null,
                'First payment due' => $terms['first_payment_due_date'] ?? null,
            ] as $key => $value)
                <dt class="col-sm-5">{{ $key }}</dt><dd class="col-sm-7 text-break">{{ $value ?? 'Unavailable' }}</dd>
            @endforeach
        </dl>
    </section>
    <section class="admin-card mb-4">
        <h2 class="h5">Rental billing summary</h2>
        <a class="d-inline-block mb-2" href="{{ route('admin.payments.bills.index', ['tenancy_id' => $record->id]) }}">View tenancy bills</a>
        @if ($summary)
            <?php $currency = $record->currency ?? 'MYR'; ?>
            <dl class="row mb-0">
                @foreach ([
                    'Scheduled bill records' => $summary['bill_count'], 'Fully credited bills' => $summary['completed_count'],
                    'Currently outstanding bills' => $outstanding->count(), 'Overdue bills' => $overdue, 'Upcoming eligible bills' => $upcoming,
                    'Recognized bill credits' => $money($summary['confirmed'], $currency),
                    'Verified Sandbox credits' => $money($summary['verified_sandbox'], $currency),
                    'Remaining current balance' => $money($summary['outstanding'], $currency),
                    'Remaining upcoming commitments' => $money($summary['upcoming'], $currency),
                ] as $key => $value)<dt class="col-sm-7">{{ $key }}</dt><dd class="col-sm-5">{{ $value }}</dd>@endforeach
            </dl>
            <p class="small text-secondary mb-0">Sandbox credits represent test payments. Recognized credits can include legacy records with an unconfirmed payment environment.</p>
            @if ($issues || $summary['ignored_payments'] || $summary['schedule_mismatch'])
                <p class="small text-danger mb-0">Recorded billing evidence requires review.</p>
            @endif
        @else <p class="mb-0">Billing totals are unavailable because a recorded amount could not be interpreted.</p>@endif
    </section>
@endif
<section class="admin-card">
    <h2 class="h5">Recorded milestones</h2>
    <ol class="mb-0">
        @forelse ($timeline as $event => $at)
            <li class="mb-2">{{ $event }} <time class="text-secondary" datetime="{{ $at->toIso8601String() }}">{{ $date($at) }} MYT</time></li>
        @empty <li>No dated milestones recorded.</li>@endforelse
    </ol>
    @if($tenancy && $record->end_date)<p class="mt-2 mb-0">Recorded end date {{ $record->end_date->format('d M Y') }}</p>@endif
</section>
@endsection
