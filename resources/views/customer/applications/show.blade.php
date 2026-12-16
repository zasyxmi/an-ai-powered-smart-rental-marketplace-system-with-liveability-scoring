@extends('layouts.app')
@section('title','My Application Details')
@section('content')
<a class="btn btn-outline-primary mb-3" href="{{ route('agreements.index') }}">Tenancy Agreements</a>
<a href="{{ route('tenant.applications.index') }}">My Applications</a>
<section class="property-panel mt-3"><h1 class="h3">Application Details</h1>
@include('chat.entry', ['chatEntry' => $chatEntry, 'application' => $application])
@include('customer.applications._property')
@include('customer.applications._status')
@include('properties._pricing-breakdown', ['pricing' => $application->pricing_snapshot])
<dl class="row mt-3">
<dt class="col-sm-4">Submitted</dt><dd class="col-sm-8">{{ ($application->submitted_at ?? $application->created_at)?->format('d M Y H:i') }}</dd>
<dt class="col-sm-4">Preferred move-in date</dt><dd class="col-sm-8">{{ $application->move_in_date->format('d M Y') }}</dd>
<dt class="col-sm-4">Duration</dt><dd class="col-sm-8">{{ $application->duration_months }} months</dd>
<dt class="col-sm-4">Occupants</dt><dd class="col-sm-8">{{ $application->requested_slots }}</dd>
<dt class="col-sm-4">Your message</dt><dd class="col-sm-8 text-break">{{ $application->message ?: 'No message provided.' }}</dd>
<dt class="col-sm-4">Reviewed</dt><dd class="col-sm-8">{{ $application->reviewed_at?->format('d M Y H:i') ?? 'Not reviewed yet' }}</dd>
@if($application->status === 'rejected' && $application->rejection_reason)<dt class="col-sm-4">Rejection reason</dt><dd class="col-sm-8 text-break">{{ $application->rejection_reason }}</dd>@endif
</dl><p class="small text-secondary">An approved application does not represent a completed tenancy or successful payment.</p>
</section>
@endsection
