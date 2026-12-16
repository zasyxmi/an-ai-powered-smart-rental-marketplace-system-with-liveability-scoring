@extends('layouts.admin')
@section('title', 'Properties')
@section('content')
<x-admin.page-header title="Properties" subtitle="Review marketplace listings and rental availability."/>
<div class="row row-cols-2 row-cols-xl-4 g-3 mb-4">
    @foreach ($summary as $label => $value)
        <div class="col"><div class="admin-card h-100"><div class="text-secondary">{{ $label }}</div><strong class="fs-4">{{ $value }}</strong></div></div>
    @endforeach
</div>
<section class="admin-card mb-4">
    <form class="row g-3 align-items-end" method="GET" action="{{ route('admin.properties.index') }}">
        <div class="col-12 col-lg-4">
            <label class="form-label" for="property-search">Search properties</label>
            <input class="form-control" id="property-search" type="search" name="q" maxlength="100" value="{{ $filters['q'] ?? '' }}" placeholder="Property, location or landlord">
        </div>
        @foreach (\App\Http\Controllers\Admin\PropertyManagementController::FILTERS as $field => $options)
            <div class="col-6 col-lg-2">
                <label class="form-label" for="filter-{{ $field }}">{{ ucfirst(str_replace('_',' ',$field)) }}</label>
                <select class="form-select" name="{{ $field }}" id="filter-{{ $field }}">
                    <option value="">All</option>
                    @foreach ($options as $option)
                        <option value="{{ $option }}" @selected(($filters[$field] ?? '') === $option)>{{ ucfirst(str_replace('_',' ',$option)) }}</option>
                    @endforeach
                </select>
            </div>
        @endforeach
        @foreach (['min_rent'=>'Min rent (RM)','max_rent'=>'Max rent (RM)','min_score'=>'Min score','max_score'=>'Max score'] as $field=>$label)
            <div class="col-6 col-lg-2">
                <label class="form-label" for="{{ $field }}">{{ $label }}</label>
                <input class="form-control" type="number" min="0" step="0.01" @if(str_ends_with($field,'score')) max="100" @endif name="{{ $field }}" id="{{ $field }}" value="{{ $filters[$field] ?? '' }}">
            </div>
        @endforeach
        <div class="col-6 col-lg-2"><label class="form-label" for="sort">Sort by</label><select class="form-select" id="sort" name="sort">
            @foreach (\App\Http\Controllers\Admin\PropertyManagementController::SORTS as $value=>$label)
                <option value="{{ $value }}" @selected(($filters['sort'] ?? 'newest') === $value)>{{ $label }}</option>
            @endforeach
        </select></div>
        <div class="col-6 col-lg-2"><label class="form-label" for="per_page">Per page</label><select class="form-select" id="per_page" name="per_page">
            @foreach ([10,25,50] as $size)<option value="{{ $size }}" @selected((int) ($filters['per_page'] ?? 10) === $size)>{{ $size }}</option>@endforeach
        </select></div>
        <div class="col-12 d-flex flex-wrap gap-2">
            <button class="btn btn-primary" type="submit">Apply filters</button>
            <a class="btn btn-outline-secondary" href="{{ route('admin.properties.index') }}">Reset filters</a>
        </div>
        @if ($errors->any())<div class="col-12 text-danger" role="alert">{{ $errors->first() }}</div>@endif
    </form>
</section>
<section class="admin-card">
    <h2 class="h5" id="property-results">Listings</h2>
    @if ($properties->isEmpty())
        <p class="mb-0">No properties match these filters.</p>
    @else
        <div class="table-responsive" role="region" aria-labelledby="property-results" tabindex="0">
            <table class="table align-middle">
                <thead><tr><th>Property</th><th>Landlord</th><th>Rent</th><th>Liveability</th><th>Slots</th><th>Publication</th><th>Moderation</th><th>Created</th><th>Action</th></tr></thead>
                <tbody>
                @foreach ($properties as $listing)
                    @php($capacity = $slots->overview($listing))
                    <tr>
                        <th scope="row"><div class="d-flex gap-2 align-items-center">
                            <img class="rounded object-fit-cover" width="56" height="42" loading="lazy" alt="" src="{{ $listing->images->first()?->displayUrl() ?? asset('images/development/room.svg') }}">
                            <span class="text-break">{{ $listing->title }}<small class="d-block text-secondary">{{ $listing->city }}, {{ $listing->state }} · {{ ucfirst($listing->property_type) }}</small></span>
                        </div></th>
                        <td>{{ $listing->landlordProfile?->user?->name ?? 'Unavailable' }}</td>
                        <td class="text-nowrap">RM {{ number_format((float) $listing->monthly_rent, 2) }}<small class="d-block">{{ $listing->pricing_type === 'per_pax' ? 'Per person / month' : 'Fixed / month' }}</small></td>
                        <td>{{ $listing->score_current ? ($listing->liveability_score ?? 'Unavailable') : 'Unavailable' }}</td>
                        <td>{{ $capacity['inconsistent'] || $listing->invalid_occupied || $listing->invalid_reservations ? 'Unavailable' : $capacity['occupied'].' / '.$listing->total_slots }}<small class="d-block">Occupied / total</small></td>
                        <td>{{ ucfirst($listing->status) }}</td>
                        <td><span class="badge {{ $listing->isModerationHidden() ? 'text-bg-warning' : 'text-bg-light' }}">{{ $listing->isModerationHidden() ? 'Hidden' : 'Clear' }}</span></td>
                        <td class="text-nowrap">{{ $listing->created_at?->timezone('Asia/Kuala_Lumpur')->format('d M Y') ?? '—' }}</td>
                        <td><a class="btn btn-sm btn-outline-primary text-nowrap" href="{{ route('admin.properties.show',$listing) }}">View Details</a></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
    {{ $properties->links('pagination::bootstrap-5') }}
</section>
@endsection
