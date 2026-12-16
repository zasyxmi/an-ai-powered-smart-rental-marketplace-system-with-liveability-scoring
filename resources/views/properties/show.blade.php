@extends('layouts.app')
@section('title', 'Property Details')
@section('content')
<a class="btn btn-sm btn-outline-secondary mb-4" href="{{ route('properties.index', $filters) }}">← Browse Properties</a>
<div class="page-intro d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4"><div><h1 class="h2 text-break">{{ $property->title }}</h1><p class="text-secondary mb-0">{{ $property->city }}, {{ $property->state }}</p></div><span class="badge account-badge">{{ ucfirst($property->property_type) }}</span></div>
@include('landlord.properties._images', ['manage' => false])
<div class="row g-4">
    <div class="col-lg-8">
        <section class="property-panel mb-4">@include('properties._location-map', ['editable' => false])</section>
        <section class="property-panel mb-4"><h2 class="h5 mb-3">About this property</h2><p class="property-description text-break">{{ $property->description }}</p><h3 class="h6">Location</h3><p class="text-break">{{ $property->address }}, {{ $property->postcode }} {{ $property->city }}, {{ $property->state }}</p><p class="small-muted mb-0">Listed by {{ $property->landlordProfile->user->name }}</p></section>
        <section class="property-panel mb-4"><h2 class="h5 mb-3">House rules</h2>
            @if ($property->rules)
                <dl class="row mb-0"><dt class="col-sm-6">Preferred gender</dt><dd class="col-sm-6">{{ ucfirst($property->rules->preferred_gender ?? 'No preference') }}</dd><dt class="col-sm-6">Preferred occupation</dt><dd class="col-sm-6 text-break">{{ $property->rules->preferred_occupation ?? 'Not specified' }}</dd><dt class="col-sm-6">Minimum rental duration</dt><dd class="col-sm-6">{{ $property->rules->minimum_stay_months }} months</dd>@foreach (['smoking_allowed' => 'Smoking', 'pets_allowed' => 'Pets', 'visitors_allowed' => 'Visitors', 'cooking_allowed' => 'Cooking'] as $field => $label)<dt class="col-sm-6">{{ $label }}</dt><dd class="col-sm-6">{{ $property->rules->$field ? 'Allowed' : 'Not allowed' }}</dd>@endforeach<dt class="col-sm-6">Quiet environment</dt><dd class="col-sm-6">{{ $property->rules->quiet_environment === null ? 'Not specified' : ($property->rules->quiet_environment ? 'Yes — landlord declared' : 'No') }}</dd></dl>
                @if ($property->rules->additional_rules)<h3 class="h6 mt-3">Additional house rules</h3><p class="property-description text-break mb-0">{{ $property->rules->additional_rules }}</p>@endif
            @else<p class="small-muted mb-0">House rules have not been specified.</p>@endif
        </section>
        <section class="property-panel mb-4"><h2 class="h5 mb-3">Nearby facilities</h2>
            @if ($property->nearbyFacilities->reject(fn ($facility) => $facility->source === 'development_mock' || str_starts_with($facility->external_place_id ?? '', 'mock:'))->isNotEmpty())
                <p class="small-muted">Stored nearby facility records are shown below. Availability and freshness depend on the source records.</p>
                <ul class="list-group list-group-flush">
                    @foreach ($property->nearbyFacilities->reject(fn ($facility) => $facility->source === 'development_mock' || str_starts_with($facility->external_place_id ?? '', 'mock:')) as $facility)
                        <li class="list-group-item px-0">
                            <strong class="text-break">{{ $facility->name }}</strong>
                            <span class="d-block small-muted">{{ ucfirst($facility->category) }} ·
                                @if ($facility->distance_meters === null)
                                    Distance not calculated
                                @else
                                    {{ number_format((float) $facility->distance_meters / 1000, 2) }} km
                                @endif
                                @if ($facility->source === 'development_mock') · Development mock @endif
                            </span>
                            @if ($facility->address)<span class="d-block small-muted text-break">{{ $facility->address }}</span>@endif
                        </li>
                    @endforeach
                </ul>
            @else
                <p class="small-muted mb-0">Nearby facilities information is not available yet.</p>
            @endif
            @include('properties._nearby-explorer')
        </section>
        @include('properties._ask-ai')
    </div>
    <aside class="col-lg-4">
        <section class="property-panel mb-4"><h2 class="h5">Your preference match</h2>@include('properties._match', ['showBreakdown' => true])<a class="small d-inline-block mt-3" href="{{ route('properties.index', $filters) }}">Adjust your preferences</a></section>
        <section class="property-panel mb-4"><h2 class="h4">RM {{ number_format((float) $property->monthly_rent, 2) }}<span class="small-muted"> {{ ($property->pricing_type ?? 'fixed') === 'per_pax' ? '/ pax / month' : '/ month (fixed)' }}</span></h2><p class="text-secondary">Platform service fee: RM {{ number_format((float) $property->platform_fee, 2) }}</p>@include('landlord.properties._slots')
            @guest<a class="btn btn-primary w-100 mt-4" href="{{ route('properties.apply', $property) }}">Apply for Rental</a><p class="small-muted mt-2 mb-0">Sign in with a verified tenant account to continue.</p>@else
                @if (auth()->user()->role === 'tenant' && auth()->user()->account_status === 'active')
                    @if($latestApplication)<p class="small mt-3">Your latest application: <strong>{{ ucfirst($latestApplication->status) }}</strong>@if($latestApplication->reservation_released_at) (reservation released)@endif</p>@endif
                    @if($hasActiveApplication)
                        <p class="small-muted">You already have an active application for this property.</p><a class="btn btn-outline-primary w-100" href="{{ route('tenant.applications.index') }}">My Applications</a>
                    @elseif($property->total_slots <= $property->occupied_slots + $property->reserved_slots)
                        <p class="small-muted">No rental slots are currently available.</p>
                    @else
                        <a class="btn btn-primary w-100 mt-4" href="{{ route('properties.apply', $property) }}">{{ ($latestApplication?->status === 'rejected' || $latestApplication?->reservation_released_at) ? 'Apply Again' : 'Apply for Rental' }}</a>
                    @endif
                    @unless(auth()->user()->hasVerifiedEmail())<p class="small-muted mt-2 mb-0">Verify your email before continuing.</p>@endunless
                @else<p class="small-muted mt-4 mb-0">Rental applications are available to verified, active tenant accounts.</p>@endif
            @endguest
        </section>
        @include('properties._liveability')
    </aside>
</div>
@endsection

