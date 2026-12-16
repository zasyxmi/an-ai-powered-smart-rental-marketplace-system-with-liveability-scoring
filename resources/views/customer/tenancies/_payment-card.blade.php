<section class="property-panel tenant-payment mb-4" aria-labelledby="next-payment-title">
    <div class="d-flex flex-wrap justify-content-between align-items-start gap-3">
        <div><p class="eyebrow mb-2">Your monthly rent</p><h2 class="h4" id="next-payment-title">Next Rental Payment</h2></div>
        @if($payment)<span class="badge rounded-pill text-bg-{{ match($payment['label']) {'Overdue'=>'danger','Due Today','Due Soon','Payment Processing'=>'warning','Paid'=>'success',default=>'secondary'} }}">{{ $payment['label'] }}</span>@endif
    </div>
    @if($payment)
        <p class="text-secondary mb-2">{{ $payment['rental']->agreement_snapshot['property']['title'] ?? $payment['rental']->property?->title ?? 'Your rental' }} · Bill #{{ $payment['rental']->id }}-{{ $payment['row']['bill']->billing_sequence }}</p>
        <p class="tenant-rent-amount mb-1">{{ $payment['row']['bill']->currency === 'MYR' ? 'RM' : $payment['row']['bill']->currency }} {{ $payment['row']['remaining'] }}</p>
        <p class="mb-3">Remaining balance · Due {{ $payment['row']['bill']->due_date->format('d M Y') }}</p>
        <p class="small text-secondary">{{ $payment['reason'] }}</p>
        <div class="d-flex flex-wrap gap-2"><a class="btn {{ $payment['can_pay'] ? 'btn-primary btn-lg' : 'btn-outline-primary' }}" href="{{ $payment['url'] }}">{{ $payment['can_pay'] ? $payment['action'] : 'View Bill' }}</a>
        @if($payment['can_pay'])<a class="btn btn-outline-secondary align-self-center" href="{{ route('tenant.tenancies.show', $payment['rental']) }}#monthly-bills">All monthly bills</a>@endif</div>
        <p class="small text-secondary mb-0 mt-3">Each payment covers one monthly bill.</p>
    @else
        <p class="h5 mt-3">No Outstanding Bill</p><p class="text-secondary">You have no outstanding rental bills.</p>
        <a class="btn btn-outline-primary" href="{{ route('tenant.tenancies.index') }}">My Tenancy & Bills</a>
    @endif
</section>
