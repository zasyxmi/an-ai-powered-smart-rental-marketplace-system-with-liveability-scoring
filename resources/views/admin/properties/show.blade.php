@extends('layouts.admin')
@section('title', 'Property Details')
@section('content')
<a class="btn btn-outline-secondary mb-3" href="{{ route('admin.properties.index') }}">Back to Properties</a>
<x-admin.page-header :title="$listing->title" subtitle="Property details and moderation"/>
<div class="row g-3 mb-4">
    <section class="col-lg-8"><div class="admin-card h-100">
        <h2 class="h5">Listing information</h2>
        <div class="d-flex flex-wrap gap-2 mb-3">
            <span class="badge text-bg-light">Publication · {{ ucfirst($listing->status) }}</span>
            <span class="badge {{ $listing->isModerationHidden() ? 'text-bg-warning' : 'text-bg-light' }}">{{ $listing->isModerationHidden() ? 'Hidden by administrator' : 'Moderation clear' }}</span>
            <span class="badge text-bg-light">{{ $discoverable ? 'Discoverable' : 'Unavailable for discovery' }}</span>
        </div>
        <div class="row g-2 mb-3">
            @forelse ($listing->images as $image)
                <div class="col-6 col-md-4"><img class="w-100 rounded object-fit-cover" style="aspect-ratio:4/3" loading="lazy" src="{{ $image->displayUrl() }}" alt="{{ $image->caption ?: 'Property photo' }}"></div>
            @empty
                <div class="col-6 col-md-4"><img class="w-100 rounded" src="{{ asset('images/development/room.svg') }}" alt="Property illustration"></div>
            @endforelse
        </div>
        <p class="text-break">{{ $listing->description }}</p>
        <dl class="row mb-0">
            @foreach ([
                'Property type'=>ucfirst($listing->property_type), 'Furnishing'=>ucfirst(str_replace('_',' ',$listing->furnishing ?? 'Unavailable')),
                'Address'=>implode(', ',array_filter([$listing->address,$listing->postcode,$listing->city,$listing->state])),
                'Coordinates'=>$listing->latitude !== null && $listing->longitude !== null ? $listing->latitude.', '.$listing->longitude : null,
                'Monthly rent'=>'RM '.number_format((float) $listing->monthly_rent,2).($listing->pricing_type === 'per_pax' ? ' per person' : ' fixed'),
                'Deposit'=>$listing->deposit_amount === null ? null : 'RM '.number_format((float) $listing->deposit_amount,2),
                'Minimum stay'=>$listing->rules?->minimum_stay_months ? $listing->rules->minimum_stay_months.' months' : null,
                'Amenities'=>implode(', ',array_filter($listing->amenities ?? [], 'is_string')),
            ] as $label=>$value)
                <dt class="col-sm-4">{{ $label }}</dt><dd class="col-sm-8 text-break">{{ $value ?: 'Unavailable' }}</dd>
            @endforeach
        </dl>
    </div></section>
    <div class="col-lg-4 d-grid gap-3">
        <section class="admin-card">
            <h2 class="h5">Landlord</h2>
            @if ($owner)
                <div class="d-flex align-items-center gap-2">
                    <span class="profile-avatar" aria-hidden="true">
                        @if ($avatar)<img class="rounded-circle object-fit-cover" width="40" height="40" alt="" src="{{ $avatar }}">@else{{ mb_strtoupper(mb_substr(trim($owner->name) ?: '?',0,1)) }}@endif
                    </span>
                    <strong class="text-break">{{ $owner->name }}</strong>
                </div>
                <p class="text-break mb-2">{{ $owner->email }}<br>{{ $owner->phone ?: 'Phone unavailable' }}</p>
                <p>{{ ucfirst($owner->account_status) }} · {{ $owner->hasVerifiedEmail() ? 'Email verified' : 'Email unverified' }}</p>
                @if ($ownerUrl)<a href="{{ $ownerUrl }}">View User Details</a>@endif
            @else <p>Owner information unavailable.</p>@endif
        </section>
        <section class="admin-card">
            <h2 class="h5">Rental capacity</h2>
            @if ($capacity['inconsistent'] || $listing->invalid_occupied || $listing->invalid_reservations)
                <p>Capacity needs review.</p>
            @else
                <dl class="row mb-0">
                    @foreach (['Total'=>$listing->total_slots,'Occupied'=>$capacity['occupied'],'Reserved'=>$capacity['reserved'],'Available'=>$capacity['available']] as $label=>$value)
                        <dt class="col-7">{{ $label }}</dt><dd class="col-5">{{ $value }}</dd>
                    @endforeach
                </dl>
            @endif
        </section>
        <section class="admin-card">
            <h2 class="h5">Liveability Score</h2>
            @if ($listing->liveabilityScoreRecord?->calculated_at
                && $listing->liveabilityScoreRecord->calculation_version === \App\Services\LiveabilityScoreService::VERSION
                && $listing->liveability_score !== null
                && $listing->liveabilityScoreRecord->overall_score === $listing->liveability_score)
                <p class="fs-4">{{ $listing->liveability_score }} / 100</p>
                <dl class="row mb-0">
                    @foreach (\App\Services\LiveabilityScoreService::WEIGHTS as $category => $weight)
                        <dt class="col-7">{{ ucfirst($category) }}</dt><dd class="col-5">{{ $listing->liveabilityScoreRecord->category_scores[$category] ?? '—' }}</dd>
                    @endforeach
                </dl>
            @else <p>Unavailable</p>@endif
        </section>
    </div>
</div>
<div class="row g-3 mb-4">
    <section class="col-md-6"><div class="admin-card h-100">
        <h2 class="h5">House rules</h2>
        <ul class="mb-0">
            @foreach (['smoking_allowed'=>'Smoking','pets_allowed'=>'Pets','visitors_allowed'=>'Visitors','cooking_allowed'=>'Cooking'] as $field=>$label)
                <li>{{ $label }} · {{ match ($listing->rules?->{$field}) {true=>'Allowed',false=>'Restricted',default=>'Unspecified'} }}</li>
            @endforeach
            @if ($listing->rules?->quiet_environment !== null)<li>Quiet environment · {{ $listing->rules->quiet_environment ? 'Yes' : 'No' }}</li>@endif
        </ul>
    </div></section>
    <section class="col-md-6"><div class="admin-card h-100">
        <h2 class="h5">Recorded nearby facilities</h2>
        @if ($listing->officialNearbyFacilities->isNotEmpty())<p class="small text-secondary">Recorded from Google Places</p>@endif
        <ul class="mb-0">
            @forelse ($listing->officialNearbyFacilities as $facility)
                <li class="text-break">{{ $facility->facility_name ?: ucfirst($facility->category) }} @if($facility->distance_meters !== null) · {{ number_format($facility->distance_meters) }} m @endif</li>
            @empty <li>Nearby facilities are unavailable.</li>@endforelse
        </ul>
    </div></section>
</div>
<section class="admin-card mb-4">
    <h2 class="h5">Recent rental applications</h2>
    <div class="table-responsive"><table class="table mb-0"><thead><tr><th>Reference</th><th>Applicant</th><th>Slots</th><th>Status</th><th>Submitted</th><th>Reviewed</th></tr></thead><tbody>
        @forelse ($applications as $application)
            <tr><td><a href="{{ route('admin.applications.show', $application) }}">#{{ $application->id }}</a></td><td>{{ $application->tenantProfile?->user?->name ?? 'Unavailable' }}</td><td>{{ $application->requested_slots }}</td><td>{{ ucfirst($application->status) }}</td><td>{{ $application->submitted_at?->timezone('Asia/Kuala_Lumpur')->format('d M Y') ?? '—' }}</td><td>{{ $application->reviewed_at?->timezone('Asia/Kuala_Lumpur')->format('d M Y') ?? '—' }}</td></tr>
        @empty <tr><td colspan="6">No applications recorded.</td></tr>@endforelse
    </tbody></table></div>
</section>
<section class="admin-card mb-4">
    <h2 class="h5">Recent tenancies</h2>
    <div class="table-responsive"><table class="table mb-0"><thead><tr><th>Reference</th><th>Tenant</th><th>Agreed monthly rent</th><th>Slots</th><th>Period</th><th>Status</th><th>Agreement</th></tr></thead><tbody>
        @forelse ($rentals as $rental)
            <tr><td><a href="{{ route('admin.tenancies.show', $rental) }}">#{{ $rental->id }}</a></td><td>{{ $rental->customer?->name ?? 'Unavailable' }}</td><td>{{ $rental->monthly_rent === null ? 'Unavailable' : 'RM '.number_format((float) $rental->monthly_rent,2) }}</td><td>{{ $rental->occupied_slots }}</td><td>{{ $rental->start_date?->format('d M Y') ?? '—' }} to {{ $rental->end_date?->format('d M Y') ?? '—' }}</td><td>{{ ucfirst(str_replace('_',' ',$rental->status)) }}</td><td>{{ $rental->customer_accepted_at ? 'Accepted' : ($rental->status === 'awaiting_acceptance' ? 'Awaiting acceptance' : ($rental->status === 'declined' ? 'Declined' : 'Unavailable')) }}</td></tr>
        @empty <tr><td colspan="7">No tenancies recorded.</td></tr>@endforelse
    </tbody></table></div>
</section>
@can('adminModerate',$listing)
    @php($action = $listing->isModerationHidden() ? 'restore' : 'hide')
    @php($label = $action === 'hide' ? 'Hide Listing' : 'Restore Listing')
    <details class="admin-card mb-4" @if($errors->any()) open @endif>
        <summary class="fw-semibold">{{ $label }}</summary>
        <p class="mt-3">{{ $action === 'hide' ? 'Hide this property from rental discovery and pause new rental commitments.' : 'Remove administrator moderation. Ordinary publication and availability rules will apply.' }}</p>
        @if ($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
        <form method="POST" action="{{ route('admin.properties.moderate',[$listing,$action]) }}">
            @csrf
            @method('PATCH')
            <input type="hidden" name="revision" value="{{ $listing->moderationVersion() }}">
            <label class="form-label" for="moderation-reason">Administrative reason</label>
            <textarea class="form-control mb-3" rows="3" required minlength="10" maxlength="500" name="reason" id="moderation-reason">{{ old('reason') }}</textarea>
            <label class="form-label" for="moderation-password">Your administrator password</label>
            <input class="form-control mb-3" required type="password" autocomplete="current-password" name="current_password" id="moderation-password">
            <button class="btn {{ $action === 'hide' ? 'btn-danger' : 'btn-primary' }}" type="submit">{{ $label }}</button>
        </form>
    </details>
@endcan
<section class="admin-card">
    <h2 class="h5">Moderation history</h2>
    <ul class="list-unstyled mb-0">
        @forelse ($history as $event)
            <li class="py-2 border-bottom text-break"><strong>{{ $event->action === 'property.listing.hidden' ? 'Listing hidden' : 'Listing restored' }}</strong> · Admin #{{ $event->actor_id }} · {{ $event->occurred_at->timezone('Asia/Kuala_Lumpur')->format('d M Y, H:i') }}<p class="mb-0">{{ $event->reason }}</p></li>
        @empty <li>No moderation actions recorded.</li>@endforelse
    </ul>
</section>
@endsection
