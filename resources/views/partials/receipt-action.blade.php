@php($isLandlordReceipt = auth()->user()->role === 'landlord')
@if($receiptReference)
    <a class="btn {{ $compact ? 'btn-outline-primary' : 'btn-primary' }} receipt-download text-wrap" href="{{ route($isLandlordReceipt ? 'landlord.payments.receipt' : 'tenant.payments.receipt', $receiptTransaction) }}" aria-label="Download PDF receipt for transaction {{ $receiptTransaction->transaction_reference }}">
        <span aria-hidden="true">↓</span> {{ $compact ? 'Download Receipt' : ($isLandlordReceipt ? 'Download Payment Receipt' : 'Download PDF Receipt') }}
    </a>
    @unless($compact)
        <p class="small text-secondary mt-2 mb-1 text-break">Receipt reference: {{ $receiptReference }}</p>

        @if($isLandlordReceipt)<p class="small text-secondary mb-0">It does not confirm a bank settlement to the landlord.</p>@endif
    @endunless
@else
    <p class="small text-secondary mb-0">{{ in_array($receiptTransaction->status, \App\Models\PaymentTransaction::UNRESOLVED, true) ? 'Receipt available after payment verification.' : 'A PDF receipt is unavailable for this transaction.' }}</p>
@endif
