@extends('layouts.admin')
@section('title', $tenancy ? 'Tenancies' : 'Rental Applications')
@section('content')
<?php $route = $tenancy ? 'admin.tenancies' : 'admin.applications'; ?>
<x-admin.page-header :title="$tenancy ? 'Tenancies' : 'Rental Applications'" :subtitle="$tenancy ? 'Monitor agreements, rental periods and billing.' : 'Track applications and landlord decisions.'"/>
<div class="row row-cols-2 row-cols-xl-4 g-3 mb-4">
    @foreach ($summary as $label => $count)
        <div class="col"><div class="admin-card h-100"><div class="text-secondary">{{ $label }}</div><strong class="fs-4">{{ number_format($count) }}</strong></div></div>
    @endforeach
</div>
<section class="admin-card mb-4">
    <h2 class="h5">Operational monitoring</h2>
    <div class="d-flex flex-wrap gap-2">
        @foreach ($operations as $key => $label)
            <a class="btn btn-sm btn-outline-secondary text-start" href="{{ route($route.'.index', ['stage' => $key]) }}">{{ $label }} <strong>{{ number_format($stages[$key]) }}</strong></a>
        @endforeach
    </div>
</section>
<section class="admin-card mb-4">
    <form action="{{ route($route.'.index') }}" method="GET" class="row g-3 align-items-end">
        <div class="col-12 col-lg-4">
            <label class="form-label" for="search">Search</label>
            <input class="form-control" type="search" name="q" id="search" maxlength="100" value="{{ $filters['q'] ?? '' }}" placeholder="Reference, property or participant">
        </div>
        @foreach (['status' => array_combine($statuses, array_map(fn ($status) => ucfirst(str_replace('_', ' ', $status)), $statuses)),
            'stage' => $operations, 'sort' => $sorts, 'per_page' => [10 => 10, 25 => 25, 50 => 50]]
            + ($tenancy ? ['agreement' => $agreements] : ['pricing' => ['fixed' => 'Fixed', 'per_pax' => 'Per pax']]) as $key => $options)
            <div class="col-6 col-lg-2">
                <label class="form-label" for="{{ $key }}">{{ ucfirst(str_replace('_', ' ', $key)) }}</label>
                <select class="form-select" name="{{ $key }}" id="{{ $key }}">
                    @unless(in_array($key, ['sort','per_page'], true))<option value="">All</option>@endunless
                    @foreach ($options as $value => $label)
                        <option value="{{ $value }}" @selected((string) ($filters[$key] ?? '') === (string) $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
        @endforeach
        @foreach ($dates as $key => $column)
            @foreach (['from','to'] as $edge)
                <?php $field = $key.'_'.$edge; ?>
                <div class="col-6 col-lg-3">
                    <label class="form-label" for="{{ $field }}">{{ ucfirst($key) }} {{ $edge }}</label>
                    <input class="form-control" type="date" name="{{ $field }}" id="{{ $field }}" value="{{ $filters[$field] ?? '' }}">
                </div>
            @endforeach
        @endforeach
        <div class="col-12">
            <details @if(isset($filters['property_id']) || isset($filters['tenant_id']) || isset($filters['landlord_id'])) open @endif>
                <summary>Filter by linked record</summary>
                <div class="row g-2 mt-1">
                    @foreach (['property' => 'Property ID', 'tenant' => 'Tenant user ID', 'landlord' => 'Landlord user ID'] as $key => $label)
                        <div class="col-sm-4"><label class="form-label" for="{{ $key }}_id">{{ $label }}</label>
                            <input class="form-control" type="number" min="1" name="{{ $key }}_id" id="{{ $key }}_id" value="{{ $filters[$key.'_id'] ?? '' }}"></div>
                    @endforeach
                </div>
            </details>
        </div>
        <div class="col-12 d-flex flex-wrap gap-2">
            <button class="btn btn-primary" type="submit">Apply filters</button>
            <a class="btn btn-outline-secondary" href="{{ route($route.'.index') }}">Reset filters</a>
        </div>
        @if($errors->any())<p class="col-12 text-danger" role="alert">{{ $errors->first() }}</p>@endif
    </form>
</section>
<section class="admin-card">
    <h2 id="monitoring-results" class="h5">Results</h2>
    @if ($records->isEmpty())
        <p class="mb-0">No records match these filters.</p>
    @else
        <p class="small text-secondary">{{ $records->firstItem() }}–{{ $records->lastItem() }} of {{ number_format($records->total()) }} matching records</p>
        <div class="table-responsive" role="region" aria-labelledby="monitoring-results" tabindex="0">
            <table class="table align-middle">
                <thead><tr><th>Reference</th><th>Property</th><th>Tenant</th><th>Landlord</th><th>Occupants</th><th>{{ $tenancy ? 'Agreed monthly rent' : 'Recorded requested rent' }}</th><th>Status</th><th>{{ $tenancy ? 'Rental period' : 'Submitted' }}</th><th>Action</th></tr></thead>
                <tbody>
                    @foreach ($records as $record)
                        @php
                            $snapshot = $tenancy ? $record->agreement_snapshot ?? [] : [];
                            $tenant = $tenancy ? $record->customer : $record->tenantProfile?->user;
                            $landlord = $tenancy ? $record->landlord : ($record->recordedLandlord?->user ?? $record->rental?->landlord ?? $record->property?->landlordProfile?->user);
                            $rent = $tenancy ? ($snapshot['terms']['monthly_rent'] ?? $record->monthly_rent) : ($record->pricing_snapshot['monthly_rent'] ?? null);
                        @endphp
                        <tr>
                            <th scope="row">#{{ $record->id }}</th>
                            <td class="text-break">{{ $snapshot['property']['title'] ?? $record->property?->title ?? 'Unavailable' }}</td>
                            <td class="text-break">{{ $snapshot['customer']['name'] ?? $tenant?->name ?? 'Unavailable' }}</td>
                            <td class="text-break">{{ $snapshot['landlord']['name'] ?? $landlord?->name ?? 'Unavailable' }}</td>
                            <td>{{ $tenancy ? ($snapshot['occupants'] ?? $record->occupied_slots) : $record->requested_slots }}</td>
                            <td class="text-nowrap">{{ is_numeric($rent) ? (($tenancy ? ($record->currency ?? 'MYR') : 'MYR').' '.number_format((float)$rent, 2)) : 'Unavailable' }}</td>
                            <td><span class="badge text-bg-light">{{ ucfirst(str_replace('_', ' ', $record->status)) }}</span>
                                @if ($tenancy)<small class="d-block">{{ $record->customer_accepted_at ? 'Accepted' : ($record->declined_at ? 'Declined' : ($record->agreement_created_at ? 'Prepared' : 'Agreement unrecorded')) }}</small>@endif
                            </td>
                            <td class="text-nowrap">
                                @if ($tenancy){{ $record->start_date?->format('d M Y') ?? '—' }}<br>{{ $record->end_date?->format('d M Y') ?? '—' }}
                                @else{{ $record->submitted_at?->timezone('Asia/Kuala_Lumpur')->format('d M Y') ?? 'Unavailable' }}@endif
                            </td>
                            <td><a class="btn btn-sm btn-outline-primary text-nowrap" href="{{ route($route.'.show', $record->id) }}">View Details</a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    {{ $records->links('pagination::bootstrap-5') }}
</section>
@endsection
