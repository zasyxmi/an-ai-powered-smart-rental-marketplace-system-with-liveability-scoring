@extends('layouts.app')
@section('title','Tenancy Agreements')
@section('content')
<header class="agreement-page-heading"><h1 class="h3">Tenancy Agreements</h1><p class="text-secondary">Review and manage your tenancy agreements.</p></header>
<div class="list-group agreement-list">
    @forelse($agreements as $rental)
        <a class="list-group-item list-group-item-action" href="{{ route('agreements.show',$rental) }}">
            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                <strong class="text-break">{{ $rental->agreement_snapshot['property']['title'] ?? 'Tenancy proposal #'.$rental->id }}</strong>
                <span class="badge text-bg-secondary">{{ ucwords(str_replace('_',' ',$rental->status)) }}</span>
            </div>
            @if($rental->agreement_reference)
                <small class="text-secondary text-break d-block mt-1">Reference: {{ $rental->agreement_reference }}</small>
            @endif
        </a>
    @empty
        <div class="empty-state"><p>No tenancy agreements are available yet.</p><a class="btn btn-outline-primary" href="{{ route('tenant.applications.index') }}">My Applications</a></div>
    @endforelse
</div>
<div class="mt-3">{{ $agreements->links('pagination::bootstrap-5') }}</div>
@endsection

