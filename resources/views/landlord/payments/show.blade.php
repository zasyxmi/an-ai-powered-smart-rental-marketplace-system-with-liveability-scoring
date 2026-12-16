@extends('layouts.app')
@section('title', 'Rental Payment Details')
@section('content')
<header class="mb-4"><a class="d-inline-block mb-3" href="{{ route('landlord.rent-collection.index') }}">← Back to Rent Collection</a><p class="eyebrow">PAYMENT RECORD</p><h1 class="h2">Rental Payment Details</h1><p class="text-secondary text-break">{{ $row['property'] }}</p></header>
<section class="card card-body p-md-4 mb-4"><h2 class="h5">Payment Overview</h2>
    <div class="d-flex flex-wrap gap-2 mb-3"><span class="badge text-bg-{{ $row['badge'] }} text-wrap">{{ $row['label'] }}</span></div>
@if($transaction->environment === 'sandbox')<p class="small text-secondary mb-3">Demo payment (Sandbox) — This does not confirm an actual transfer of funds.</p>@endif
    <dl class="row mb-0"><dt class="col-sm-5">Transaction reference</dt><dd class="col-sm-7 text-break">{{ $transaction->transaction_reference }}</dd><dt class="col-sm-5">Requested amount</dt><dd class="col-sm-7">{{ $transaction->currency }} {{ $row['amount'] }}</dd><dt class="col-sm-5">Verified gross rental credit</dt><dd class="col-sm-7">{{ $row['verified_amount'] !== null ? $transaction->currency.' '.$row['verified_amount'] : 'Not confirmed' }}</dd><dt class="col-sm-5">Payment date (Malaysia)</dt><dd class="col-sm-7">{{ $transaction->paid_at?->timezone('Asia/Kuala_Lumpur')->format('d M Y, H:i') ?? 'No confirmed payment date' }}</dd><dt class="col-sm-5">Initiated (Malaysia)</dt><dd class="col-sm-7">{{ $transaction->initiated_at->timezone('Asia/Kuala_Lumpur')->format('d M Y, H:i') }}</dd><dt class="col-sm-5">Payment method</dt><dd class="col-sm-7">{{ $row['method'] }}</dd></dl>
    <div class="mt-3">@include('partials.receipt-action', ['receiptTransaction' => $transaction, 'receiptReference' => $receiptReferences[$transaction->id] ?? null, 'compact' => false])</div>
    <p class="small text-secondary mb-0 mt-3">Verified rental payments do not confirm landlord bank settlement.</p>
</section>
<section class="card card-body p-md-4 mb-4"><h2 class="h5">Rental Information</h2>
    <dl class="row mb-0"><dt class="col-sm-5">Property</dt><dd class="col-sm-7 text-break">{{ $row['property'] }}</dd><dt class="col-sm-5">Tenant</dt><dd class="col-sm-7">{{ $transaction->payer?->name ?? 'Not recorded' }}</dd><dt class="col-sm-5">Tenancy</dt><dd class="col-sm-7"><a href="{{ route('landlord.tenancies.show', $bill->rental_id) }}">Tenancy #{{ $bill->rental_id }}</a></dd><dt class="col-sm-5">Billing period</dt><dd class="col-sm-7">{{ $bill->period_start?->format('d M Y') }} – {{ $bill->period_end?->format('d M Y') }}</dd><dt class="col-sm-5">Bill amount</dt><dd class="col-sm-7">{{ $bill->currency }} {{ $billSummary['amount'] }}</dd><dt class="col-sm-5">Bill status</dt><dd class="col-sm-7">{{ $billSummary['label'] }}</dd><dt class="col-sm-5">Verified paid toward bill</dt><dd class="col-sm-7">{{ $bill->currency }} {{ $billSummary['confirmed'] }}</dd><dt class="col-sm-5">Remaining bill balance</dt><dd class="col-sm-7">{{ $bill->currency }} {{ $billSummary['remaining'] }}</dd></dl>
</section>
<details class="card card-body p-md-4"><summary class="fw-semibold">Advanced Financial Breakdown</summary>
    @if($allocation)
    <dl class="row mt-3 mb-0"><dt class="col-sm-6">Gross verified rental (MYR)</dt><dd class="col-sm-6">{{ $allocation['collected'] }}</dd><dt class="col-sm-6">Recognized platform commission (MYR)</dt><dd class="col-sm-6">{{ $allocation['recognized_commission'] }}</dd><dt class="col-sm-6">Expected landlord allocation (MYR)</dt><dd class="col-sm-6">{{ $allocation['expected_landlord'] ?? 'Not recorded (legacy)' }}</dd><dt class="col-sm-6">Gateway charge (MYR)</dt><dd class="col-sm-6">{{ $allocation['gateway_charge'] ?? 'Not reported' }}</dd><dt class="col-sm-6">Landlord settlement</dt><dd class="col-sm-6">{{ $allocation['settlement'] }}</dd></dl>
    @else
    <p class="mt-3">No verified credited allocation is available for this payment attempt. No landlord settlement is confirmed.</p>
    @endif
    <p class="small text-secondary mb-0 mt-3">Expected allocation is not a completed bank payout.</p>
</details>
@endsection
