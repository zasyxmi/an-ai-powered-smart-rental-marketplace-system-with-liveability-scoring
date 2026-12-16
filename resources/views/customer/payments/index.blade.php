@extends('layouts.app')
@section('title', 'Payment History')
@section('content')
<header class="mb-4">
    <p class="eyebrow">YOUR RENTAL PAYMENTS</p>
    <h1 class="h2">Payment History</h1>
    <p class="text-secondary mb-0">Review your rental payments and track the status of each payment attempt.</p>
</header>
@if($transactions->getCollection()->contains('environment', 'sandbox'))<p class="small text-secondary">Demo records are test payments, not actual funds transferred.</p>@endif
<section aria-label="Lifetime payment summary" class="mb-4">
    <h2 class="h6 text-secondary">Lifetime totals · independent of filters</h2>
    <div class="row g-3">
        <div class="col-md-4"><div class="card card-body h-100"><span class="text-secondary">Verified rental payments (MYR)</span><strong class="fs-3">{{ $summary['verified'] }}</strong><small>Credited payments only</small></div></div>
        <div class="col-md-4"><div class="card card-body h-100"><span class="text-secondary">Verified transactions</span><strong class="fs-3">{{ $summary['count'] }}</strong><small>Excludes duplicate attempts</small></div></div>
        <div class="col-md-4"><div class="card card-body h-100"><span class="text-secondary">Awaiting verification / review</span><strong class="fs-3">{{ $summary['awaiting'] }}</strong><small>Not included in verified totals</small></div></div>
    </div>
</section>
<form method="GET" action="{{ route('tenant.payment-history.index') }}" class="card card-body mb-4" aria-label="Filter payment history">
    <div class="row g-3">
        <div class="col-md-6 col-lg-3"><label class="form-label" for="history-property">Property</label><select id="history-property" name="property" class="form-select"><option value="">All properties</option>@foreach($properties as $property)<option value="{{ $property->id }}" @selected((string)($filters['property'] ?? '') === (string)$property->id)>{{ $property->title }}</option>@endforeach</select></div>
        <div class="col-md-6 col-lg-3"><label class="form-label" for="history-status">Attempt status</label><select id="history-status" name="status" class="form-select"><option value="">All statuses</option>@foreach($statuses as $value => $label)<option value="{{ $value }}" @selected(($filters['status'] ?? '') === $value)>{{ $label }}</option>@endforeach</select></div>
        <div class="col-md-6 col-lg-3"><label class="form-label" for="history-from">From</label><input id="history-from" class="form-control" type="date" name="from" value="{{ $filters['from'] ?? '' }}"></div>
        <div class="col-md-6 col-lg-3"><label class="form-label" for="history-to">To</label><input id="history-to" class="form-control" type="date" name="to" value="{{ $filters['to'] ?? '' }}"></div>
        <div class="col-md-8"><label class="form-label" for="history-reference">Transaction reference</label><input id="history-reference" class="form-control" type="search" name="reference" maxlength="26" value="{{ $filters['reference'] ?? '' }}" placeholder="Search your payment reference"></div>
        <div class="col-md-4 d-flex flex-wrap gap-2 align-items-end"><button class="btn btn-primary" type="submit">Apply Filters</button><a class="btn btn-outline-secondary" href="{{ route('tenant.payment-history.index') }}">Reset Filters</a></div>
    </div>
    <p class="small text-secondary mt-3 mb-0">Dates show payment time, or the start time for unpaid attempts.</p>
</form>
<section aria-label="Payment transactions">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3"><h2 class="h5 mb-0">Transactions</h2><span class="small text-secondary">{{ $transactions->total() }} matching record(s)</span></div>
    @forelse($transactions as $transaction)
        @php($row = $rows[$transaction->id])
        <article class="card card-body mb-3">
            <div class="row g-3 align-items-center">
                <div class="col-lg-4">
                    <h3 class="h6 mb-1 text-break">{{ $row['property'] }}</h3>
                    <p class="small text-secondary mb-1">Bill #{{ $transaction->rentalBill->rental_id }}-{{ $transaction->rentalBill->billing_sequence }} · {{ $transaction->rentalBill->period_start?->format('d M Y') ?? 'Not recorded' }} – {{ $transaction->rentalBill->period_end?->format('d M Y') ?? 'Not recorded' }}</p>
                    <small class="text-break">Reference: {{ $transaction->transaction_reference }}</small>
                </div>
                <div class="col-sm-6 col-lg-3">
                    <span class="badge text-bg-{{ $row['badge'] }} text-wrap">{{ $row['label'] }}</span>
                    
                    <div class="small mt-1">{{ $row['method'] }}</div>
                </div>
                <div class="col-sm-6 col-lg-3">
                    <div>Attempt: {{ $transaction->currency }} {{ $row['amount'] }}</div>
                    <div class="small">Verified credited: {{ $row['verified_amount'] !== null ? $transaction->currency.' '.$row['verified_amount'] : 'Not confirmed' }}</div>
                    <div class="small text-secondary">{{ $transaction->paid_at ? 'Payment: '.$transaction->paid_at->timezone('Asia/Kuala_Lumpur')->format('d M Y, H:i') : 'Initiated: '.$transaction->initiated_at->timezone('Asia/Kuala_Lumpur')->format('d M Y, H:i') }}</div>
                </div>
                <div class="col-lg-2"><div class="d-flex flex-column align-items-start gap-2"><a class="btn btn-outline-secondary" href="{{ route('tenant.payment-history.show', $transaction) }}" aria-label="View payment {{ $transaction->transaction_reference }}">View Details</a>@include('partials.receipt-action', ['receiptTransaction' => $transaction, 'receiptReference' => $receiptReferences[$transaction->id] ?? null, 'compact' => true])</div></div>
            </div>
        </article>
    @empty
        <div class="card card-body py-5 text-center">
            <h3 class="h5">{{ count(array_filter($filters)) ? 'No payments match your filters' : 'No payment records yet' }}</h3>
            <p class="text-secondary">{{ count(array_filter($filters)) ? 'Try adjusting or resetting your filters.' : 'Your rental payment history will appear here once you make a payment.' }}</p>
            <div><a class="btn btn-outline-primary" href="{{ route('tenant.tenancies.index') }}">My Tenancy &amp; Bills</a></div>
        </div>
    @endforelse
    <div class="mt-3">{{ $transactions->links('pagination::bootstrap-5') }}</div>
</section>
@endsection
