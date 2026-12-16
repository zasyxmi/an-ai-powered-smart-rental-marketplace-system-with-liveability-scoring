@extends('layouts.app')
@section('title','Payment Verification')
@section('content')
<section class="property-panel"><h1 class="h3">{{ $settled ? 'Payment Successful' : 'Payment Pending' }}</h1>
@if($settled)<p class="alert alert-success">Your monthly rental bill is paid.</p>
@elseif($browserFailure)<p class="alert alert-warning">The actual provider result has not been verified. Check payment status before trying again.</p>
@else<p class="alert alert-info">Payment awaiting verification. Please check the payment status.</p>@endif
<p>Tenancy #{{ $bill->rental_id }} · Monthly bill #{{ $bill->billing_sequence }}</p>@unless($settled)<p>Do not pay again until the payment status is confirmed.</p>@endunless
@if($attempt->environment === 'sandbox')<p class="small text-secondary">Demo payment — No actual funds transferred.</p>@endif
<div class="mb-3">@include('partials.receipt-action', ['receiptTransaction' => $attempt, 'receiptReference' => $receiptReferences[$attempt->id] ?? null, 'compact' => false])</div>
@unless($settled)<form method="POST" action="{{ route('tenant.payments.verify', $attempt->id) }}" class="mb-3">@csrf<button class="btn btn-primary" type="submit">Verify Payment</button><p class="small text-secondary">Check the latest payment status.</p></form>@endunless
<a class="btn btn-outline-primary" href="{{ route('tenant.bills.show',['tenancy'=>$bill->rental_id,'bill'=>$bill->id]) }}">Back to Rental Bills</a></section>
@endsection
