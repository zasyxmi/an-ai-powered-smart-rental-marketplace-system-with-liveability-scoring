@extends('layouts.app')
@section('title', 'Landlord dashboard')
@section('content')
<x-portal-hero class="portal-hero-landlord"
    :title="'Welcome back, '.auth()->user()->name"
    description="Review applications, manage your rentals and track rent collection.">
    <a class="btn portal-hero-action" href="{{ route('landlord.properties.create') }}">Add Property <span aria-hidden="true">+</span></a>
</x-portal-hero>

<section class="portal-metrics portal-metrics-landlord" aria-label="Rental portfolio overview">
    <x-portal-metric label="My Properties" :value="$propertyCount" :href="route('landlord.properties.index')" icon="home"/>
    <x-portal-metric label="New Applications" :value="$unseenApplications" :href="route('landlord.applications.index')" icon="document"/>
    <x-portal-metric label="Active Tenancies" :value="$activeTenancies" :href="route('landlord.tenancies.index', ['status' => 'active'])" icon="key"/>
    <x-portal-metric label="Expected Monthly Rent" :value="'RM '.number_format((float) $expectedRent, 2)" :href="route('landlord.tenancies.index')" icon="dashboard"/>
</section>

<div class="portal-landlord-grid">
    <section class="property-panel portal-priority-panel">
        <h2 class="h4 mb-3">Action Required</h2>
        <div class="portal-attention">
            <a class="btn {{ $unseenApplications > 0 ? 'border border-danger border-2 bg-danger-subtle text-danger' : 'btn-outline-primary' }}" data-application-indicator href="{{ route('landlord.applications.index') }}">
                Rental Applications
                @if($unseenApplications > 0)<span class="badge text-bg-danger ms-2">NEW <span class="visually-hidden">unseen applications:</span> {{ $unseenApplications }}</span>@endif
            </a>
            <p class="mt-3 mb-0">
                @if($pendingApplications)
                    {{ $pendingApplications }} application(s) awaiting your decision.
                    <a href="{{ route('landlord.applications.index', ['status' => 'pending']) }}">Review pending applications</a>
                @else
                    No applications are awaiting your decision.
                @endif
            </p>
        </div>
    </section>

    <section class="property-panel">
        <div class="portal-section-heading">
            <h2 class="h4 mb-0">Rent Collection</h2>
            <a href="{{ route('landlord.rent-collection.index') }}">View collection <span aria-hidden="true">→</span></a>
        </div>
        <dl class="portal-collection-facts">
            <div><dt>Verified rent collected</dt><dd>RM {{ $verifiedCollected }}</dd><small>All recorded periods</small></div>
            <div><dt>Currently overdue</dt><dd>RM {{ $overdueAmount }}</dd><small>{{ $overdueCount }} bill(s) with a balance</small></div>
        </dl>
        <details class="small text-secondary">
            <summary>How these totals are calculated</summary>
            <p class="mt-2 mb-0">Expected rent includes contracted rent for future-start active tenancies. Verified credits reflect tenant payments. Bank settlement is tracked separately. Future bills are not overdue.</p>
        </details>
    </section>
</div>

@if($recentActivity->isNotEmpty())
    <section class="property-panel">
        <h2 class="h4">Recent Activity</h2>
        <ul class="list-group list-group-flush">
            @foreach($recentActivity as $activity)
                <li class="list-group-item px-0">
                    <p class="mb-1">{{ $activity->data['message'] ?? 'Rental update' }}</p>
                    <time class="small text-secondary" datetime="{{ $activity->created_at->toIso8601String() }}">{{ $activity->created_at->format('d M Y H:i') }}</time>
                </li>
            @endforeach
        </ul>
    </section>
@endif
@endsection
