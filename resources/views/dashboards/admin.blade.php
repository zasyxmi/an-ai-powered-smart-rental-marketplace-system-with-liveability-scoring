@extends('layouts.admin')
@section('title', 'Admin dashboard')
@push('styles')<link rel="stylesheet" href="{{ asset('css/admin-dashboard.css') }}?v={{ filemtime(public_path('css/admin-dashboard.css')) }}">@endpush
@section('content')
@php($d = $overview)
<div class="admin-dashboard">
    <x-admin.page-header title="Marketplace Overview" subtitle="Your rental marketplace at a glance.">
        <x-slot:actions><form method="GET" action="{{ route('admin.dashboard') }}" class="dashboard-filter"><label for="admin-range">Analytics period</label><div><select class="form-select" id="admin-range" name="range">@foreach(\App\Services\AdminDashboardService::RANGES as $value=>$label)<option value="{{ $value }}" @selected($d['range']===$value)>{{ $label }}</option>@endforeach</select><button class="btn btn-primary" type="submit">Apply</button></div></form></x-slot:actions>
    </x-admin.page-header>
    <p class="dashboard-snapshot">Current snapshot · {{ now('Asia/Kuala_Lumpur')->format('d M Y') }}</p>
    <div class="dashboard-kpis">
        <x-admin.kpi label="Total Users" :value="$d['marketplaceUsers']" icon="users" hint="Registered tenants and landlords"/>
        <x-admin.kpi label="Total Properties" :value="array_sum($d['properties'])" icon="home"/>
        <x-admin.kpi label="Active Tenancies" :value="$d['activeTenancies']" icon="key" :href="route('admin.tenancies.index', ['stage' => 'active'])"/>
        <x-admin.kpi label="Pending Applications" :value="$d['applications']['pending'] ?? 0" icon="document" hint="Awaiting landlord decisions" :href="route('admin.applications.index', ['stage' => 'pending'])"/>
    </div>

    <nav class="d-flex flex-wrap gap-2 mt-3" aria-label="Dashboard shortcuts">
        <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.analytics.index') }}">Analytics and Reports</a>
        <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.api-monitoring.index') }}">AI and API Monitoring</a>
        <a class="btn btn-sm btn-outline-secondary" href="{{ route('admin.terminations.index', ['status' => 'on_hold']) }}">Tenancy terminations requiring review</a>
    </nav>

    <section class="dashboard-section" aria-labelledby="marketplace-activity"><div class="dashboard-section-heading"><h2 id="marketplace-activity">Marketplace Activity</h2><span>{{ \App\Services\AdminDashboardService::RANGES[$d['range']] }}</span></div>
        @include('admin.partials.dashboard-charts')
    </section>

    @include('admin.partials.financial-overview')
    <div class="dashboard-support-grid dashboard-section">
        <section class="admin-card" aria-labelledby="property-occupancy"><header class="dashboard-card-heading"><h2 id="property-occupancy">Property Occupancy</h2><p>Current eligible rental capacity</p></header>@if($d['capacityIssues']['projection_drift'])<p class="small text-warning">{{ $d['capacityIssues']['projection_drift'] }} listing capacity record(s) need review. Current totals use tenancy and reservation records.</p>@endif
        @if(!$d['capacityReliable'])<p class="small text-danger" role="status">Capacity statistics unavailable: {{ $d['capacityIssues']['invalid'] }} inconsistent record(s) need review.</p>@else
        @if($d['slots']['total'] > 0)<div class="dashboard-occupancy-total"><strong>{{ $d['occupancy'] }}%</strong><span>occupied</span></div>@endif
        <p class="small text-secondary">Reservations shown separately</p>
        @include('admin.partials.chart-breakdown', ['chart' => $d['charts']['occupancy'], 'empty' => 'No rental slots available for analysis.', 'percentages' => true])@endif<dl class="admin-facts"><dt>Active listings</dt><dd>{{ $d['activeListings'] }}</dd><dt>Available listings</dt><dd>{{ $d['capacityReliable'] ? $d['availableListings'] : 'Unavailable' }}</dd><dt>Fully occupied properties</dt><dd>{{ $d['capacityReliable'] ? $d['fullListings'] : 'Unavailable' }}</dd><dt>Fully reserved / mixed full</dt><dd>{{ $d['capacityReliable'] ? $d['fullyReservedListings'] : 'Unavailable' }}</dd></dl></section>
        @include('admin.partials.requires-attention')
    </div>

    @include('admin.partials.recent-activities', ['activities' => $d['recent']])
</div>
@endsection
