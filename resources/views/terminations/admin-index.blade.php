@extends('layouts.admin')
@section('title', 'Tenancy terminations')
@section('content')
<x-admin.page-header title="Tenancy Terminations" subtitle="Review recorded proposals, handovers and settlements."/>
@if (! $available)
    <p class="admin-card">Termination monitoring is unavailable until the required migration is applied.</p>
@else
    <div class="row g-3 mb-4">
        @foreach (['Total' => array_sum($counts), 'Pending review' => ($counts['pending_review'] ?? 0) + ($counts['awaiting_agreement'] ?? 0), 'Scheduled' => $counts['scheduled'] ?? 0, 'Awaiting handover' => $counts['awaiting_handover'] ?? 0, 'On hold' => $counts['on_hold'] ?? 0, 'Completed' => $counts['completed'] ?? 0] as $label => $value)
            <div class="col-6 col-lg"><div class="admin-card h-100"><span class="small text-secondary">{{ $label }}</span><div class="h5 mb-0">{{ $value }}</div></div></div>
        @endforeach
    </div>
    <form method="GET" action="{{ route('admin.terminations.index') }}" class="admin-card mb-4">
        <div class="row g-3 align-items-end">
            @include('admin.api-monitoring._dates')
            @foreach (['status' => ['Status', \App\Models\TenancyTermination::STATUSES], 'type' => ['Type', \App\Models\TenancyTermination::TYPES], 'initiator' => ['Initiating party', ['tenant' => 'Tenant', 'landlord' => 'Landlord']], 'settlement' => ['Settlement record', ['recorded' => 'Recorded', 'pending' => 'Pending']], 'sort' => ['Sort', ['newest' => 'Newest', 'oldest' => 'Oldest']]] as $field => [$label, $options])
                <div class="col-sm-6 col-xl-3"><label class="form-label" for="filter-{{ $field }}">{{ $label }}</label><select id="filter-{{ $field }}" class="form-select" name="{{ $field }}">
                    @unless ($field === 'sort')<option value="">All</option>@endunless
                    @foreach ($options as $value => $option)<option value="{{ $value }}" @selected(($filters[$field] ?? null) === $value)>{{ $option }}</option>@endforeach
                </select></div>
            @endforeach
            @foreach (['tenancy' => 'Tenancy ID', 'property' => 'Property ID', 'tenant' => 'Tenant ID', 'landlord' => 'Landlord ID'] as $field => $label)
                <div class="col-6 col-xl-3"><label class="form-label" for="filter-{{ $field }}">{{ $label }}</label><input id="filter-{{ $field }}" name="{{ $field }}" type="number" min="1" class="form-control" value="{{ $filters[$field] ?? '' }}"></div>
            @endforeach
            <div class="col d-flex flex-wrap gap-2"><button class="btn btn-primary" type="submit">Apply filters</button><a class="btn btn-outline-secondary" href="{{ route('admin.terminations.index') }}">Reset</a></div>
        </div>
    </form>
    <section class="admin-card">
        @if ($records->isEmpty())
            <p class="mb-0">No termination records match the selected period and filters.</p>
        @else
            <div class="table-responsive"><table class="table table-sm align-middle" aria-label="Tenancy termination records">
                <thead><tr><th scope="col">Record</th><th scope="col">Property and participants</th><th scope="col">Type and initiator</th><th scope="col">Requested / effective date</th><th scope="col">Status</th><th scope="col">Details</th></tr></thead>
                <tbody>@foreach ($records as $record)
                    <tr><th scope="row">#{{ $record->id }}<div class="small text-secondary">Tenancy #{{ $record->rental_id }}</div></th>
                        <td class="text-break">{{ $record->rental->agreement_snapshot['property']['title'] ?? $record->rental->property?->title ?? 'Unavailable' }}<div class="small text-secondary">{{ $record->rental->customer?->name }} · {{ $record->rental->landlord?->name }}</div></td>
                        <td>{{ \App\Models\TenancyTermination::TYPES[$record->type] }}<div class="text-secondary small">{{ (int) $record->initiator_id === (int) $record->rental->customer_id ? 'Tenant' : 'Landlord' }}</div></td>
                        <td>{{ $record->requested_date->toDateString() }} / {{ $record->effective_date->toDateString() }}</td>
                        <td>{{ \App\Models\TenancyTermination::STATUSES[$record->status] }}</td>
                        <td><a href="{{ route('admin.terminations.show', $record) }}">View details</a></td>
                    </tr>
                @endforeach</tbody>
            </table></div>
            {{ $records->links('pagination::bootstrap-5') }}
        @endif
    </section>
@endif
@endsection
