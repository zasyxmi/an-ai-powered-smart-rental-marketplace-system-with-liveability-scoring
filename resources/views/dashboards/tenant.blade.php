@extends('layouts.app')
@section('title', 'Tenant dashboard')
@section('content')
<x-portal-hero class="portal-hero-tenant"
    :title="'Welcome back, '.\Illuminate\Support\Str::before(auth()->user()->name, ' ').'.'"
    description="Stay on top of your rent, tenancy and applications."/>

<section class="portal-metrics portal-metrics-tenant" aria-label="Rental overview">
    <x-portal-metric label="Active tenancies" :value="$portal['active']" :href="route('tenant.tenancies.index', ['status' => 'active'])" icon="key"/>
    <x-portal-metric label="Outstanding rent" :value="'RM '.$portal['outstanding']" :href="route('tenant.tenancies.index').'#rental-bills'" icon="dashboard"/>
    <x-portal-metric label="Pending applications" :value="$portal['pending']" :href="route('tenant.applications.index')" icon="document"/>
</section>

<div class="portal-tenant-grid">
    @include('customer.tenancies._payment-card', ['payment' => $portal['payment']])

    <section aria-labelledby="current-rental-title" class="property-panel portal-current-rental mb-4">
        <div class="portal-section-heading">
            <h2 class="h4 mb-0" id="current-rental-title">My Current Rental</h2>
            @if(count($portal['rentals']))
                <a href="{{ route('tenant.tenancies.index') }}">View all <span class="visually-hidden">tenancies</span><span aria-hidden="true"> →</span></a>
            @endif
        </div>
        <div class="portal-rental-list">
            @forelse($portal['rentals'] as $rental)
                @include('customer.tenancies._rental-card', ['rental' => $rental])
            @empty
                <div class="empty-state">
                    <h3 class="h5">Your next home starts here</h3>
                    <p>{{ $portal['pending'] ? 'Your application is waiting for landlord review.' : ($portal['approved'] ? 'Check My Applications for the next steps while your landlord prepares the tenancy.' : 'Browse available rentals to find a place that suits you.') }}</p>
                    <a class="btn btn-primary" href="{{ route(($portal['pending'] || $portal['approved']) ? 'tenant.applications.index' : 'properties.index') }}">{{ ($portal['pending'] || $portal['approved']) ? 'Track My Applications' : 'Browse Properties' }}</a>
                </div>
            @endforelse
        </div>
        @if($portal['awaiting'])
            <p class="small mt-3 mb-0">{{ $portal['awaiting'] }} agreement(s) awaiting acceptance. <a href="{{ route('agreements.index') }}">Review your agreements</a></p>
        @endif
    </section>
</div>

@if($portal['activity']->isNotEmpty())
    <section class="property-panel">
        <h2 class="h4">Recent Activity</h2>
        <ul class="list-group list-group-flush">
            @foreach($portal['activity'] as $activity)
                <li class="list-group-item px-0">
                    <p class="mb-1">{{ $activity->data['message'] ?? 'Rental update' }}</p>
                    <time class="small text-secondary" datetime="{{ $activity->created_at->toIso8601String() }}">{{ $activity->created_at->format('d M Y, H:i') }}</time>
                </li>
            @endforeach
        </ul>
    </section>
@endif
@endsection
