@extends('layouts.app')
@section('title','My Applications')
@section('content')
<h1 class="h3">My Applications</h1>
<p class="text-secondary">Track your rental applications and review landlord decisions.</p>
<div class="row g-3 mb-4">@foreach(['total'=>'Total Applications','pending'=>'Pending Applications','approved'=>'Approved Applications','rejected'=>'Rejected Applications'] as $key=>$label)<div class="col-6 col-lg-3"><div class="card card-body"><span>{{ $label }}</span><strong class="h4">{{ $key === 'total' ? $total : ($counts[$key] ?? 0) }}</strong></div></div>@endforeach</div>
<form class="d-flex flex-wrap gap-2 align-items-center mb-3" action="{{ route('tenant.applications.index') }}" method="GET"><label for="status">Status</label><select class="form-select w-auto" name="status" id="status"><option value="">All statuses</option>@foreach(['pending','approved','rejected'] as $status)<option value="{{ $status }}" @selected(($filters['status'] ?? '') === $status)>{{ ucfirst($status) }}</option>@endforeach</select><button class="btn btn-primary">Filter</button></form>
<p class="small text-secondary">Track your applications and landlord decisions.</p>
<div class="row g-3">@forelse($applications as $application)<div class="col-lg-6"><article class="card card-body h-100">
@include('customer.applications._property')
@if(in_array($application->id, $unreadDecisions, true))<span class="badge text-bg-primary align-self-start mb-2">New decision</span>@endif
@include('customer.applications._status')
<p class="small mt-2">Submitted: {{ ($application->submitted_at ?? $application->created_at)?->format('d M Y H:i') }}</p>
<a class="btn btn-sm btn-outline-secondary mt-auto" href="{{ route('tenant.applications.show',$application) }}">View Application Details</a>
</article></div>@empty<div class="col-12"><div class="alert alert-info">{{ $total ? 'No applications match this status.' : 'You have not submitted any rental applications yet.' }} <a href="{{ route('properties.index') }}">Browse Properties</a></div></div>@endforelse</div>
<div class="mt-3">{{ $applications->links('pagination::bootstrap-5') }}</div>
@endsection
