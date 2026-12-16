@if ((auth()->user()->role === 'tenant' && (int) $tenancy->customer_id === (int) auth()->id()) || (auth()->user()->role === 'landlord' && (int) $tenancy->landlord_id === (int) auth()->id()))
    @if ($tenancy->status === 'active' && $tenancy->end_date && $tenancy->end_date->toDateString() <= now('Asia/Kuala_Lumpur')->addDays(7)->toDateString())
        <p class="small text-secondary mb-2">Recorded contract end {{ $tenancy->end_date->format('d M Y') }}. Use the handover workflow to confirm vacancy.</p>
    @endif
    <p><a class="btn btn-outline-primary" href="{{ route(auth()->user()->role.'.terminations.index', $tenancy) }}">Termination and handover</a></p>
@endif
