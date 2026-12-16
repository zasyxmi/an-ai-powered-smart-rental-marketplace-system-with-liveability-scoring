@extends('layouts.app')
@section('title', 'Property Details')
@section('content')
@include('landlord.properties._navigation')
@if ($property->isModerationHidden())
    <div class="alert alert-warning"><strong>Hidden by administrator.</strong> This property is unavailable for rental discovery during moderation. Contact support if you need help.</div>
@endif
<div class="d-flex flex-wrap justify-content-between gap-3 mb-4"><div><p class="eyebrow">Your rental listing</p><h1 class="h2 text-break">{{ $property->title }}</h1><p class="text-secondary mb-0">{{ $property->city }}, {{ $property->state }}</p></div>@can('update', $property)<a class="btn btn-primary align-self-start" href="{{ route('landlord.properties.edit', $property) }}">Edit Property</a>@endcan</div>
<section class="property-panel mb-4">
    <div class="row g-4"><div class="col-md-7"><span class="badge account-badge mb-3">{{ ucfirst($property->status) }}</span><p class="property-description text-break">{{ $property->description }}</p><dl class="row mb-0"><dt class="col-sm-4">Property type</dt><dd class="col-sm-8">{{ ucfirst($property->property_type) }}</dd><dt class="col-sm-4">Address</dt><dd class="col-sm-8 text-break">{{ $property->address }}, {{ $property->postcode }} {{ $property->city }}, {{ $property->state }}</dd>@if ($property->latitude !== null || $property->longitude !== null)<dt class="col-sm-4">Coordinates</dt><dd class="col-sm-8">{{ $property->latitude ?? 'Not set' }}, {{ $property->longitude ?? 'Not set' }}</dd>@endif</dl></div><div class="col-md-5"><p class="h3">RM {{ number_format((float) $property->monthly_rent, 2) }}<span class="small-muted"> {{ ($property->pricing_type ?? 'fixed') === 'per_pax' ? '/ pax / month' : '/ month (fixed)' }}</span></p><p class="text-secondary">Platform service fee: RM {{ number_format((float) $property->platform_fee, 2) }}</p>@include('landlord.properties._slots')</div></div>
</section>
<section class="property-panel mb-4"><h2 class="h5 mb-3">House rules</h2>
@if ($property->rules)
    <dl class="row mb-0"><dt class="col-sm-5">Maximum occupants / rental slots</dt><dd class="col-sm-7">{{ $property->total_slots }}</dd><dt class="col-sm-5">Preferred gender</dt><dd class="col-sm-7">{{ ucfirst($property->rules->preferred_gender ?? 'No preference') }}</dd><dt class="col-sm-5">Preferred occupation</dt><dd class="col-sm-7 text-break">{{ $property->rules->preferred_occupation ?? 'No preference' }}</dd><dt class="col-sm-5">Minimum rental duration</dt><dd class="col-sm-7">{{ $property->rules->minimum_stay_months }} months</dd>@foreach (['smoking_allowed' => 'Smoking', 'pets_allowed' => 'Pets', 'visitors_allowed' => 'Visitors', 'cooking_allowed' => 'Cooking'] as $field => $label)<dt class="col-sm-5">{{ $label }}</dt><dd class="col-sm-7">{{ $property->rules->$field ? 'Allowed' : 'Not allowed' }}</dd>@endforeach</dl>
    <p class="small-muted mt-3">Quiet environment: {{ $property->rules->quiet_environment === null ? 'Not specified' : ($property->rules->quiet_environment ? 'Yes — landlord declared' : 'No') }}</p>
    @if ($property->rules->additional_rules)<h3 class="h6 mt-3">Additional house rules</h3><p class="property-description text-break mb-0">{{ $property->rules->additional_rules }}</p>@endif
@else<p class="text-secondary mb-0">No house rules recorded yet.</p>@endif
</section>
@include('landlord.properties._images', ['manage' => false])
@include('landlord.properties._nearby-action')
@include('landlord.properties._liveability')
<section class="property-panel"><h2 class="h5 mb-3" id="listing-visibility">Listing visibility</h2>
@can('update', $property)
    <form class="d-flex flex-wrap align-items-end gap-3 mb-4" method="POST" action="{{ route('landlord.properties.status', $property) }}">@csrf @method('PATCH')<div><label class="form-label" for="status">Status</label><select class="form-select" id="status" name="status">@foreach (\App\Models\Property::OWNER_STATUSES as $status)<option value="{{ $status }}" @selected(($property->status === 'full' ? 'active' : $property->status) === $status)>{{ ucfirst($status) }}</option>@endforeach</select></div><button type="submit" class="btn btn-outline-secondary">Update visibility</button></form>
    <p class="small-muted">Active listings are published; Full is calculated automatically when all slots are occupied or reserved. Inactive and archived listings are unpublished. Rental applications, reports and financial history are retained.</p>
    <form method="POST" action="{{ route('landlord.properties.destroy', $property) }}" onsubmit="return confirm('Archive this listing? Existing application and financial history will be retained.')">@csrf @method('DELETE')<button type="submit" class="btn btn-outline-danger">Archive Property</button></form>
@else<div class="alert alert-warning mb-0">This listing is restricted by administration. You can view it, but cannot edit its details, images or visibility.</div>@endcan
</section>
@endsection

