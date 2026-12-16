@extends($admin ? 'layouts.admin' : 'layouts.app')
@section('title', 'Termination details')
@section('content')
@php
    $role = auth()->user()->role;
    $surface = $admin ? 'admin-card' : 'property-panel';
    $terms = $record->terms;
    $money = app(\App\Services\RentalBillSummaryService::class);
    $refund = $refundState ?? null;
@endphp
<header class="mb-4 d-flex flex-wrap align-items-end justify-content-between gap-2">
    <div><a href="{{ $admin ? route('admin.terminations.index') : route($role.'.terminations.index', $rental) }}">Back to termination records</a>
        <h1 class="h2 mt-2 mb-1">Termination #{{ $record->id }}</h1>
        <p class="text-secondary mb-0">{{ \App\Models\TenancyTermination::TYPES[$record->type] }} · Revision {{ $record->revision }}</p></div>
    @if (! $admin && $record->finalized_at)
        <a class="btn btn-primary" href="{{ route($role.'.terminations.statement', [$rental, $record]) }}">Download settlement statement</a>
    @endif
</header>
@if ($errors->any() && ! $admin)<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
<section class="{{ $surface }} mb-4">
    <h2 class="h5">Tenancy and handover</h2>
    <dl class="row mb-0">
        <dt class="col-sm-5">Status</dt><dd class="col-sm-7"><span class="badge text-bg-{{ $record->finalized_at ? 'success' : 'secondary' }}">{{ \App\Models\TenancyTermination::STATUSES[$record->status] }}</span></dd>
        <dt class="col-sm-5">Property</dt><dd class="col-sm-7">{{ $rental->agreement_snapshot['property']['title'] ?? $rental->property?->title ?? 'Recorded property' }}</dd>
        <dt class="col-sm-5">Tenant and landlord</dt><dd class="col-sm-7 text-break">{{ $rental->customer?->name ?? 'Unavailable' }} · {{ $rental->landlord?->name ?? 'Unavailable' }}</dd>
        <dt class="col-sm-5">Contract period</dt><dd class="col-sm-7">{{ $rental->start_date?->toDateString() }} to {{ $rental->end_date?->toDateString() }}</dd>
        <dt class="col-sm-5">Requested date</dt><dd class="col-sm-7">{{ $record->requested_date->toDateString() }}</dd>
        <dt class="col-sm-5">{{ $record->tenant_accepted_at && $record->landlord_accepted_at ? 'Agreed end date' : 'Proposed end or reported date' }}</dt><dd class="col-sm-7">{{ $record->effective_date->toDateString() }}</dd>
        <dt class="col-sm-5">Reason</dt><dd class="col-sm-7 text-break">{{ $record->reason }}</dd>
        @if ($terms['notice_record'] ?? null)<dt class="col-sm-5">Notice reported</dt><dd class="col-sm-7 text-break">{{ $terms['notice_record'] }}</dd>@endif
        <dt class="col-sm-5">Terms accepted</dt><dd class="col-sm-7">Tenant {{ $record->tenant_accepted_at ? 'confirmed' : 'pending' }} · Landlord {{ $record->landlord_accepted_at ? 'confirmed' : 'pending' }}</dd>
        <dt class="col-sm-5">Handover date</dt><dd class="col-sm-7">{{ $record->handover_date?->toDateString() ?? 'Pending' }}</dd>
        <dt class="col-sm-5">Vacant possession confirmed</dt><dd class="col-sm-7">Tenant {{ $record->tenant_handover_at ? 'confirmed' : 'pending' }} · Landlord {{ $record->landlord_handover_at ? 'confirmed' : 'pending' }}</dd>
        @if ($record->finalized_at)
            <dt class="col-sm-5">Finalized (MYT)</dt><dd class="col-sm-7">{{ $record->finalized_at->setTimezone('Asia/Kuala_Lumpur')->format('d M Y, H:i') }}</dd>
            <dt class="col-sm-5">Occupied slots released</dt><dd class="col-sm-7">{{ $record->released_slots }}</dd>
        @endif
    </dl>
    @if ($record->status === 'on_hold')
        <p class="alert alert-warning mt-2 mb-0">Occupancy remains in place. Contact support to resolve the outstanding issue. Reported abandonment requires external resolution.</p>
    @endif
    <nav class="d-flex flex-wrap gap-3 mt-3" aria-label="Related tenancy records">
        @if ($admin)
            <a href="{{ route('admin.tenancies.show', $rental) }}">Tenancy and agreement</a>
            <a href="{{ route('admin.payments.bills.index', ['tenancy_id' => $rental->id]) }}">Rental bills</a>
            <a href="{{ route('admin.payments.transactions.index', ['tenancy_id' => $rental->id]) }}">Payment transactions</a>
            @if ($rental->property_id)<a href="{{ route('admin.properties.show', $rental->property_id) }}">Property</a>@endif
            @if ($rental->customer)<a href="{{ route('admin.users.show', $rental->customer) }}">Tenant details</a>@endif
            @if ($rental->landlord)<a href="{{ route('admin.users.show', $rental->landlord) }}">Landlord details</a>@endif
        @else
            <a href="{{ route('agreements.show', $rental) }}">Recorded agreement</a>
        @endif
    </nav>
</section>
<section class="{{ $surface }} mb-4">
    <h2 class="h5">{{ $record->finalized_at ? 'Current settlement balances' : 'Settlement estimate' }}</h2>
    <p class="small text-secondary">Recorded fee cap RM {{ $money->money($terms['fee_limit_minor']) }}. Existing rent for periods that have started by the effective date remains due in full.</p>
    @if ($terms['revision_reason'] ?? null)<p class="text-break">{{ $terms['revision_reason'] }}</p>@endif
    @if ($terms['deposit_evidence'] ?? null)<p class="small text-break">Deposit evidence summary: {{ $terms['deposit_evidence'] }}</p>@endif
    @include('terminations._financial')
    @if ($refund)<p class="mb-0 mt-2">Deposit refund: {{ $refund === 'refund_acknowledge' ? 'Receipt acknowledged by tenant' : 'External refund reported by landlord' }}. Recorded by participants.</p>@endif
    @if ($record->settlement)
        <details class="mt-3">
            <summary>Financial snapshot at finalization</summary>
            @include('terminations._financial', ['current' => $record->settlement])
        </details>
    @endif
</section>
@if (! $admin)
    @include('terminations._actions')
@endif
<section class="{{ $surface }}">
    <h2 class="h5">Activity history</h2>
    <ul class="list-group list-group-flush">
        @foreach ($events as $event)
            @php
                $detail = json_decode($event->detail ?? '{}', true);
                $actor = $event->actor_id === null ? 'Scheduled processor' : ((int) $event->actor_id === (int) $rental->customer_id ? 'Tenant' : 'Landlord');
            @endphp
            <li class="list-group-item px-0">
                {{ ucfirst(str_replace('_', ' ', $event->event)) }} · {{ $actor }} · Revision {{ $event->revision }}
                <div class="small text-secondary">{{ \Carbon\CarbonImmutable::parse($event->created_at, 'UTC')->setTimezone('Asia/Kuala_Lumpur')->format('d M Y, H:i') }} MYT</div>
                @if ($detail['reason'] ?? null)<p class="small text-break mb-0">{{ $detail['reason'] }}</p>@endif
                @if (isset($detail['previous_terms']['fee_minor']))
                    <p class="small mb-0">Fee updated from RM {{ $money->money($detail['previous_terms']['fee_minor']) }} to RM {{ $money->money($detail['terms']['fee_minor']) }}.</p>
                @endif
            </li>
        @endforeach
    </ul>
    {{ $events->links('pagination::bootstrap-5') }}
</section>
@endsection
