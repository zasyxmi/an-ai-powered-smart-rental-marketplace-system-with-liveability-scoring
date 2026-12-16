@extends('layouts.app')
@section('title', 'My Properties')
@section('content')
@include('landlord.properties._navigation')
<div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4">
    <div><p class="eyebrow mb-2">Landlord workspace</p><h1 class="h2">My Properties</h1><p class="text-secondary mb-0">Your listings, house rules and rental availability in one place.</p></div>
    <a class="btn btn-primary" href="{{ route('landlord.properties.create') }}">Add New Property</a>
</div>
<div class="row g-4">
@forelse ($properties as $property)
    <div class="col-md-6 col-lg-4">
        <article class="card property-card h-100">
            <img class="card-img-top property-cover" src="{{ $property->images->first()?->displayUrl() ?? asset('images/development/room.svg') }}" alt="{{ $property->images->first()?->caption ?? 'Rental property image' }}" loading="lazy">
            <div class="card-body d-flex flex-column gap-3">
                <div><span class="badge account-badge mb-2">{{ ucfirst($property->status) }}</span><h2 class="h5 text-break"><a href="{{ route('landlord.properties.show', $property) }}">{{ $property->title }}</a></h2><p class="small-muted mb-0">{{ $property->city }}, {{ $property->state }}</p></div>
                <div><strong class="h5">RM {{ number_format((float) $property->monthly_rent, 2) }}</strong><span class="small-muted"> {{ ($property->pricing_type ?? 'fixed') === 'per_pax' ? '/ pax / month' : '/ month (fixed)' }}</span><p class="small-muted mb-0">Service fee: RM {{ number_format((float) $property->platform_fee, 2) }}</p></div>
                @include('landlord.properties._slots')
                @if ($property->isModerationHidden())<span class="badge text-bg-warning align-self-start">Hidden by administrator</span>@endif
                <div class="d-flex gap-2 mt-auto"><a class="btn btn-sm btn-outline-secondary" href="{{ route('landlord.properties.show', $property) }}">View Property</a>@can('update', $property)<a class="btn btn-sm btn-primary" href="{{ route('landlord.properties.edit', $property) }}">Edit Property</a>@endcan</div><details class="small"><summary>More management actions</summary><div class="d-flex flex-wrap gap-2 mt-2"><a href="{{ route('landlord.properties.show', $property) }}#listing-visibility">Manage Availability</a><a href="{{ route('landlord.properties.edit', $property) }}#image-heading">Manage Photos</a><a href="{{ route('landlord.applications.index', ['property_id'=>$property->id]) }}">Related Applications</a></div></details>
            </div>
        </article>
    </div>
@empty
    <div class="col-12"><div class="empty-state"><h2 class="h4">Your first listing starts here</h2><p class="text-secondary">Create your first listing with photos and house rules.</p><a class="btn btn-primary" href="{{ route('landlord.properties.create') }}">Add New Property</a></div></div>
@endforelse
</div>
<div class="mt-4">{{ $properties->links('pagination::bootstrap-5') }}</div>
@endsection

