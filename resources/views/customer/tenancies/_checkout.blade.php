@if(session('error'))<p class="alert alert-warning" role="alert">{{ session('error') }}</p>@endif
@if(session('payment_verification'))<p class="alert alert-info" role="status">{{ session('payment_verification') }}</p>@endif
@if($errors->any())<div class="alert alert-danger" role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
<p class="small text-secondary">FPX online banking · One monthly bill per payment. No additional platform surcharge.</p>
@if($attempt)<p>Payment attempt: <span class="badge text-bg-secondary">{{ str_replace('_', ' ', ucfirst($attempt->status)) }}</span></p>@endif
@if($attempt?->status === 'pending')<p class="alert alert-warning">If you already submitted payment, do not pay again. Check its status first. Continue Payment is for unfinished checkout only.</p>@endif
@if($attempt?->provider_bill_code && $row['bill']->status !== 'paid')
<form method="POST" action="{{ route('tenant.payments.verify', $attempt->id) }}" class="mb-3">@csrf<button type="submit" class="btn btn-outline-primary">Verify Payment</button><small class="d-block text-secondary">Check your payment status before trying again.</small></form>
@endif
@if($blockedExternal || ($attempt && ($attempt->status === 'verification_required' || ($attempt->provider_dispatched_at && !$attempt->provider_bill_code))))
<p class="alert alert-warning">Payment verification pending. Do not pay again. Contact support if this continues.</p>
@elseif($paymentView['can_pay'])
<details class="border rounded p-3" open><summary class="fw-semibold">{{ $attempt?->provider_bill_code ? 'Continue Payment' : 'Pay Now' }} — review payment</summary>
<div class="mt-3"><p>Tenancy #{{ $tenancy->id }} · Bill #{{ $row['bill']->billing_sequence }}</p><p>Period: {{ $row['bill']->period_start->toDateString() }} to {{ $row['bill']->period_end->toDateString() }}</p><p class="fw-bold">{{ $row['bill']->currency }} {{ $row['amount'] }} — FPX</p>
<p>Demo checkout — No actual funds transferred. Never use real banking credentials.</p>
<form method="POST" action="{{ route('tenant.bills.checkout', ['tenancy'=>$tenancy->id,'bill'=>$row['bill']->id]) }}" data-rental-checkout>@csrf
<div class="form-check mb-3"><input class="form-check-input" id="confirm-rental-payment" type="checkbox" name="confirmed" value="1" required><label class="form-check-label" for="confirm-rental-payment">I confirm the monthly amount and wish to continue to checkout.</label></div>
<button class="btn btn-primary" type="submit">{{ $attempt?->provider_bill_code ? 'Continue Payment' : 'Confirm Payment' }}</button><p class="small text-secondary mt-2" data-checkout-loading hidden role="status">Preparing checkout. Please wait and do not submit again.</p></form></div></details>
@else
<p class="alert alert-info">Checkout is unavailable for this bill. Check its status or contact support.</p>
@endif
@push('scripts')<script src="{{ asset('js/rental-checkout.js') }}" defer></script>@endpush
