@extends('layouts.app')
@section('title', 'Rent Collection')
@section('content')
<header class="landlord-page-header mb-4"><div><p class="eyebrow">RENTAL FINANCES</p><h1 class="h2">Rent Collection</h1><p class="text-secondary mb-0">Monitor rental payments and monthly bills across your properties.</p></div></header>
<p class="small text-secondary">Collections are lifetime totals, independent of filters. Outstanding rent and overdue bills are current as of {{ now('Asia/Kuala_Lumpur')->format('d M Y') }}. Future bills are excluded from current debt.</p>
<section class="row g-3 mb-3" aria-label="Rent collection summary">
    @foreach(['Verified gross rental (MYR)' => $summary['verified'], 'Verified transactions' => $summary['count'], 'Currently outstanding (MYR)' => $summary['outstanding'], 'Overdue bills' => $summary['overdue']] as $label => $value)
    <div class="col-sm-6 col-xl-3"><div class="card card-body h-100"><span class="small text-secondary">{{ $label }}</span><strong class="fs-4">{{ $value }}</strong></div></div>
    @endforeach
</section>
<p class="small text-secondary mb-4">Verified collections are not proof of landlord bank settlement. Expected rent is shown under <a href="{{ route('landlord.tenancies.index') }}#rent-collection">Manage Tenancies</a>.</p>
@if($tab === 'history' && $transactions->getCollection()->contains('environment', 'sandbox'))<p class="small text-secondary">Demo records are test payments, not actual funds received.</p>@endif
<nav class="nav nav-pills gap-2 mb-4" aria-label="Rent collection sections">
    <a class="nav-link {{ $tab === 'history' ? 'active' : '' }}" href="{{ route('landlord.rent-collection.index') }}" @if($tab === 'history') aria-current="page" @endif>Payment History</a>
    <a class="nav-link {{ $tab === 'bills' ? 'active' : '' }}" href="{{ route('landlord.rent-collection.index', ['tab' => 'bills']) }}" @if($tab === 'bills') aria-current="page" @endif>Rental Bills</a>
</nav>
<form method="GET" action="{{ route('landlord.rent-collection.index') }}" class="card card-body mb-4" aria-label="Filter rent collection">
    <input type="hidden" name="tab" value="{{ $tab }}">
    <div class="row g-3">
        <div class="col-md-6"><label for="collection-property" class="form-label">Property</label><select class="form-select" name="property" id="collection-property"><option value="">All properties</option>@foreach($properties as $property)<option value="{{ $property->id }}" @selected((string)($filters['property'] ?? '') === (string)$property->id)>{{ $property->title }}</option>@endforeach</select></div>
        <div class="col-md-6"><label for="collection-tenant" class="form-label">Tenant</label><select class="form-select" name="tenant" id="collection-tenant"><option value="">All tenants</option>@foreach($tenants as $tenant)<option value="{{ $tenant->id }}" @selected((string)($filters['tenant'] ?? '') === (string)$tenant->id)>{{ $tenant->name }}</option>@endforeach</select></div>
        @if($tab === 'history')
        <div class="col-md-4"><label for="collection-status" class="form-label">Attempt status</label><select class="form-select" name="status" id="collection-status"><option value="">All statuses</option>@foreach($statuses as $value => $label)<option value="{{ $value }}" @selected(($filters['status'] ?? '') === $value)>{{ $label }}</option>@endforeach</select></div>
        <div class="col-md-4"><label for="collection-from" class="form-label">From (Malaysia date)</label><input class="form-control" id="collection-from" name="from" type="date" value="{{ $filters['from'] ?? '' }}"></div>
        <div class="col-md-4"><label for="collection-to" class="form-label">To (Malaysia date)</label><input class="form-control" id="collection-to" name="to" type="date" value="{{ $filters['to'] ?? '' }}"></div>
        <div class="col-md-8"><label for="collection-reference" class="form-label">Transaction reference</label><input class="form-control" id="collection-reference" name="reference" type="search" maxlength="26" value="{{ $filters['reference'] ?? '' }}"></div>
        @endif
        <div class="col d-flex flex-wrap gap-2 align-items-end"><button type="submit" class="btn btn-primary">Apply Filters</button><a class="btn btn-outline-secondary" href="{{ route('landlord.rent-collection.index', ['tab' => $tab]) }}">Reset Filters</a></div>
    </div>
    @if($tab === 'history')<p class="small text-secondary mt-3 mb-0">Dates show payment time, or the start time for unpaid attempts.</p>@endif
</form>
@if($tab === 'history')
<section aria-label="Payment history"><h2 class="h5 mb-3">Payment History <small class="text-secondary">({{ $transactions->total() }} matching records)</small></h2>
@forelse($transactions as $transaction)
    @php($row = $rows[$transaction->id])
    <article class="card card-body mb-3"><div class="row g-3 align-items-center">
        <div class="col-lg-4"><h3 class="h6 text-break">{{ $row['property'] }}</h3><p class="small mb-1 text-break">Tenant: {{ $transaction->payer?->name ?? 'Not recorded' }}</p><p class="small text-secondary mb-0">{{ $transaction->rentalBill->period_start?->format('d M Y') }} – {{ $transaction->rentalBill->period_end?->format('d M Y') }}</p></div>
        <div class="col-sm-6 col-lg-3"><span class="badge text-bg-{{ $row['badge'] }} text-wrap">{{ $row['label'] }}</span><div class="small">{{ $row['method'] }}</div><small>{{ ($transaction->paid_at ?? $transaction->initiated_at)->timezone('Asia/Kuala_Lumpur')->format('d M Y, H:i') }} {{ $transaction->paid_at ? '(payment)' : '(initiated)' }}</small></div>
        <div class="col-sm-6 col-lg-3"><div>{{ $transaction->currency }} {{ $row['amount'] }}</div><small class="d-block">Verified credited: {{ $row['verified_amount'] ?? 'Not confirmed' }}</small><small class="d-block text-break">Ref: {{ $transaction->transaction_reference }}</small></div>
        <div class="col-lg-2"><div class="d-flex flex-column align-items-start gap-2"><a class="btn btn-outline-secondary" href="{{ route('landlord.rent-collection.show', $transaction) }}" aria-label="View payment {{ $transaction->transaction_reference }}">View Details</a>@include('partials.receipt-action', ['receiptTransaction' => $transaction, 'receiptReference' => $receiptReferences[$transaction->id] ?? null, 'compact' => true])</div></div>
    </div></article>
@empty
    <div class="card card-body text-center py-5"><h3 class="h5">{{ count(array_filter(\Illuminate\Support\Arr::except($filters, ['tab', 'page']))) ? 'No payments match your filters' : 'No rental payment records yet' }}</h3><p class="text-secondary mb-0">Verified tenant payments and payment attempts will appear here when available.</p></div>
@endforelse
<div class="mt-3">{{ $transactions->links('pagination::bootstrap-5') }}</div></section>
@else
<section aria-label="Monthly rental bills"><h2 class="h5 mb-3">Rental Bills <small class="text-secondary">({{ $schedules->total() }} matching records)</small></h2>
@forelse($schedules as $bill)
    @php($row = $rows[$bill->id])
    @php($label = $row['label'] === 'Verified paid' ? 'Paid' : ($bill->processing ? 'Payment Processing' : ($row['eligible'] ? ($row['future'] ? 'Upcoming' : ($bill->due_date->toDateString() < now('Asia/Kuala_Lumpur')->toDateString() ? 'Overdue' : 'Due')) : 'Non-payable')))
    <article class="card card-body mb-3"><div class="row g-3 align-items-center">
        <div class="col-lg-4"><h3 class="h6 text-break">{{ $bill->rental->agreement_snapshot['property']['title'] ?? $bill->rental->property?->title ?? 'Property unavailable' }}</h3><p class="small mb-1 text-break">Tenant: {{ $bill->rental->customer?->name ?? 'Not recorded' }}</p><small>{{ $bill->period_start?->format('d M Y') }} – {{ $bill->period_end?->format('d M Y') }}</small></div>
        <div class="col-sm-6 col-lg-3"><span class="badge text-bg-{{ match($label) {'Paid'=>'success', 'Overdue'=>'danger', 'Due','Payment Processing'=>'warning', default=>'secondary'} }}">{{ $label }}</span><small class="d-block mt-1">Due {{ $bill->due_date?->format('d M Y') }}</small></div>
        <div class="col-sm-6 col-lg-3"><div>Bill: {{ $bill->currency }} {{ $row['amount'] }}</div><small class="d-block">Verified: {{ $row['confirmed'] }}</small><small>Remaining: {{ $row['remaining'] }}</small></div>
        <div class="col-lg-2"><a class="btn btn-outline-primary" href="{{ route('landlord.tenancies.show', $bill->rental_id) }}#rent-collection">View Tenancy Bills</a></div>
    </div></article>
@empty
    <div class="card card-body text-center py-5"><h3 class="h5">No rental bills match this selection</h3><p class="text-secondary mb-0">Existing monthly schedules will appear here when available.</p></div>
@endforelse
<div class="mt-3">{{ $schedules->links('pagination::bootstrap-5') }}</div></section>
@endif
@endsection

