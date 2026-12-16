@extends('layouts.app')
@section('title', 'Apply for Rental')
@section('content')
<section class="property-panel mx-auto" style="max-width:720px">
<h1 class="h3">Apply for Rental</h1><h2 class="h5">{{ $property->title }}</h2>
<p>{{ $property->city }}, {{ $property->state }} · RM {{ number_format((float) $property->monthly_rent, 2) }} {{ ($property->pricing_type ?? 'fixed') === 'per_pax' ? '/ pax / month' : '/ month (fixed)' }}</p>
@if(session('success'))<div class="alert alert-success" role="status">{{ session('success') }} <a href="{{ route('tenant.applications.index') }}">My Applications</a></div>@endif
@if($errors->any())<div class="alert alert-danger" role="alert"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
<p class="small text-secondary">Per Pax multiplies the base rent by occupants. Fixed Price is per tenancy and does not mean exclusive occupancy of the property.</p>
<p class="small text-secondary">Submitting an application does not reserve slots or confirm a tenancy.</p>
@if($property->total_slots <= $property->occupied_slots + $property->reserved_slots)
<p class="alert alert-warning">This property currently has no available slots.</p>
@else
<form data-rental-pricing data-base-amount="{{ $property->monthly_rent }}" data-pricing-type="{{ $property->pricing_type ?? 'fixed' }}" method="POST" action="{{ route('properties.apply.store', $property) }}">@csrf
<div class="row g-3">
<div class="col-md-6"><label class="form-label" for="move_in_date">Preferred move-in date</label><input class="form-control" type="date" id="move_in_date" name="move_in_date" min="{{ today()->toDateString() }}" value="{{ old('move_in_date') }}" required></div>
<div class="col-md-6"><label class="form-label" for="duration_months">Rental duration (months)</label><input class="form-control" type="number" id="duration_months" name="duration_months" min="1" max="120" value="{{ old('duration_months', 12) }}" required></div>
<div class="col-md-6"><label class="form-label" for="requested_slots">Number of occupants</label><input class="form-control" type="number" id="requested_slots" name="requested_slots" min="1" max="{{ $property->total_slots - $property->occupied_slots - $property->reserved_slots }}" value="{{ old('requested_slots', 1) }}" required></div>
<div class="col-12"><label class="form-label" for="message">Message to landlord (optional)</label><textarea class="form-control" id="message" name="message" maxlength="2000" rows="4">{{ old('message') }}</textarea></div>
</div><p class="small mt-3" data-pricing-preview role="status" aria-live="polite"></p><button class="btn btn-primary mt-3" type="submit">Submit Application</button></form>
@endif
<a class="btn btn-outline-secondary mt-3" href="{{ route('properties.show', $property) }}">Back to Property</a>
</section>
@endsection

@pushOnce('scripts','rental-pricing')<script type="module" src="{{ asset('js/rental-pricing.js') }}"></script>@endPushOnce
