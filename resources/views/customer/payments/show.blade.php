@extends('layouts.app')
@section('title', 'Payment Details')
@section('content')
<header class="mb-4">
    <a href="{{ route('tenant.payment-history.index') }}" class="d-inline-block mb-3">← Back to Payment History</a>
    <h1 class="h2">Payment Details</h1>
    <p class="text-secondary text-break">{{ $row['property'] }}</p>
</header>
<article class="card card-body p-md-4 mb-4">
    <div class="d-flex flex-wrap align-items-center gap-2 mb-3"><span class="badge text-bg-{{ $row['badge'] }} text-wrap">{{ $row['label'] }}</span></div>
    <h2 class="h5">Transaction information</h2>
@if($transaction->environment === 'sandbox')<p class="small text-secondary mb-3">Demo payment (Sandbox) — This does not confirm an actual transfer of funds.</p>@endif
    <dl class="row mb-0">
        <dt class="col-sm-5">Transaction reference</dt><dd class="col-sm-7 text-break">{{ $transaction->transaction_reference }}</dd>
        <dt class="col-sm-5">Requested transaction amount</dt><dd class="col-sm-7">{{ $transaction->currency }} {{ $row['amount'] }}</dd>
        <dt class="col-sm-5">Amount paid (verified)</dt><dd class="col-sm-7">{{ $row['verified_amount'] !== null ? $transaction->currency.' '.$row['verified_amount'] : 'Not confirmed' }}</dd>
        <dt class="col-sm-5">Payment date (Malaysia)</dt><dd class="col-sm-7">{{ $transaction->paid_at?->timezone('Asia/Kuala_Lumpur')->format('d M Y, H:i') ?? 'No confirmed payment date' }}</dd>
        <dt class="col-sm-5">Initiated (Malaysia)</dt><dd class="col-sm-7">{{ $transaction->initiated_at->timezone('Asia/Kuala_Lumpur')->format('d M Y, H:i') }}</dd>
        <dt class="col-sm-5">Payment method</dt><dd class="col-sm-7">{{ $row['method'] }}</dd>
    </dl>
    <div class="mt-3">@include('partials.receipt-action', ['receiptTransaction' => $transaction, 'receiptReference' => $receiptReferences[$transaction->id] ?? null, 'compact' => false])</div>
    @unless($row['verified'])<p class="small text-secondary mt-3 mb-0">Payment is not confirmed. Check the related bill before paying again.</p>@endunless
</article>
<section class="card card-body p-md-4">
    <h2 class="h5">Related rental bill</h2>
    <dl class="row mb-3">
        <dt class="col-sm-5">Tenancy</dt><dd class="col-sm-7"><a href="{{ route('tenant.tenancies.show', $bill->rental_id) }}">Tenancy #{{ $bill->rental_id }}</a></dd>
        <dt class="col-sm-5">Billing period</dt><dd class="col-sm-7">{{ $bill->period_start?->format('d M Y') ?? 'Not recorded' }} – {{ $bill->period_end?->format('d M Y') ?? 'Not recorded' }}</dd>
        <dt class="col-sm-5">Due date</dt><dd class="col-sm-7">{{ $bill->due_date?->format('d M Y') ?? 'Not recorded' }}</dd>
        <dt class="col-sm-5">Bill status</dt><dd class="col-sm-7">{{ $billSummary['label'] }}</dd>
        <dt class="col-sm-5">Bill amount</dt><dd class="col-sm-7">{{ $bill->currency }} {{ $billSummary['amount'] }}</dd>
        <dt class="col-sm-5">Confirmed rental paid</dt><dd class="col-sm-7">{{ $bill->currency }} {{ $billSummary['confirmed'] }}</dd>
        <dt class="col-sm-5">Remaining balance</dt><dd class="col-sm-7">{{ $bill->currency }} {{ $billSummary['remaining'] }}</dd>
    </dl>
    <p class="small text-secondary">This payment and the remaining bill balance are shown separately.</p>
    <div><a class="btn btn-outline-primary" href="{{ route('tenant.bills.show', ['tenancy' => $bill->rental_id, 'bill' => $bill->id]) }}">View Rental Bill</a></div>
</section>
@endsection
