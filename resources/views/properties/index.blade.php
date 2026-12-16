@extends('layouts.app')
@section('title', 'Browse Properties')
@section('content')
<div class="page-intro mb-4"><h1 class="h2 mb-2">Browse Properties</h1><p class="text-secondary mb-0">Explore rental listings and choose the everyday comforts that matter to you.</p></div>
@if ($errors->any())<div class="alert alert-danger" role="alert"><p class="fw-semibold mb-2">Please check your filters:</p><ul class="mb-0">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
<form method="GET" action="{{ route('properties.index') }}">
    <div class="property-panel marketplace-search mb-4"><div class="row g-3 align-items-end">
        <div class="col-12 col-lg-6"><label class="form-label" for="q">Search properties</label><input class="form-control" type="search" id="q" name="q" maxlength="120" placeholder="Title, city, state or address" value="{{ $formFilters['q'] ?? '' }}"></div>
        <div class="col-12 col-sm-8 col-lg-4"><label class="form-label" for="sort">Sort by</label><select class="form-select" id="sort" name="sort" aria-describedby="sort-help"><option value="" @selected(($formFilters['sort'] ?? $selectedSort) === '')>Automatic (newest or best match)</option>@foreach ($sorts as $value => $label)<option value="{{ $value }}" @selected(($formFilters['sort'] ?? $selectedSort) === $value)>{{ $label }}</option>@endforeach</select></div>
        <div class="col-12 col-sm-4 col-lg-2"><button type="submit" class="btn btn-primary w-100">Search</button></div>
    </div><p class="small-muted mt-3 mb-0" id="sort-help">Automatic sorts by your preferences, or newest listings when none are selected.</p></div>
    <div class="row g-4 align-items-start">
        <aside class="col-lg-3">
            <details class="property-panel marketplace-filters" open>
                <summary class="h5 mb-3">Refine your search</summary>
                <div class="mb-3"><label class="form-label" for="preference_mode">How to use preferences</label><select class="form-select" id="preference_mode" name="preference_mode"><option value="match" @selected(($formFilters['preference_mode'] ?? 'match') === 'match')>Compare preferences</option><option value="strict" @selected(($formFilters['preference_mode'] ?? 'match') === 'strict')>Filter by preferences</option></select><p class="small-muted mt-2">Compare shows partial matches; Filter shows listings that meet your preferences.</p></div>
                <p class="small-muted">Location, budget, gender, house rules and selected facility distances determine your match. Keyword, property type and availability always filter results.</p>
                <div class="mb-3"><label class="form-label" for="occupants">Occupants for rental budget comparison</label><input class="form-control" id="occupants" name="occupants" type="number" min="1" max="1000" value="{{ $formFilters['occupants'] ?? '' }}"><p class="small-muted">Budget and rent sorting use the total monthly rent for this occupant count. Leave blank to compare per-pax listings at their single-person starting price. Occupant count alone does not add a matching criterion.</p></div>
                <details class="mb-3"><summary class="h6">Facility distance preferences</summary>
                    <p class="small-muted">Choose a maximum straight-line distance in metres. Leave blank to exclude a category from your match.</p>
                    @foreach (\App\Services\PropertyMatchingService::FACILITY_PREFERENCES as $field => $label)
                        <div class="mb-2"><label class="form-label" for="{{ $field }}">{{ $label }} (m)</label><input class="form-control form-control-sm" type="number" min="1" max="5000" step="1" id="{{ $field }}" name="{{ $field }}" value="{{ $formFilters[$field] ?? '' }}"></div>
                    @endforeach
                </details>
                @foreach (['city' => 'City', 'location' => 'Location or address'] as $field => $label)<div class="mb-3"><label class="form-label" for="{{ $field }}">{{ $label }}</label><input class="form-control" id="{{ $field }}" name="{{ $field }}" maxlength="{{ $field === 'city' ? 100 : 255 }}" value="{{ $formFilters[$field] ?? '' }}"></div>@endforeach
                @foreach (['min_rent' => 'Minimum rent (RM)', 'max_rent' => 'Maximum rent (RM)'] as $field => $label)<div class="mb-3"><label class="form-label" for="{{ $field }}">{{ $label }}</label><input class="form-control" type="number" id="{{ $field }}" name="{{ $field }}" min="0" max="99999999.99" step="0.01" value="{{ $formFilters[$field] ?? '' }}"></div>@endforeach
                <div class="mb-3"><label class="form-label" for="property_type">Property type</label><select class="form-select" id="property_type" name="property_type"><option value="">All types</option>@foreach ($types as $type)<option value="{{ $type }}" @selected(($formFilters['property_type'] ?? '') === $type)>{{ ucfirst($type) }}</option>@endforeach</select></div>
                <div class="mb-3"><label class="form-label" for="preferred_gender">Preferred gender</label><select class="form-select" id="preferred_gender" name="preferred_gender"><option value="">All preferences</option>@foreach (['female' => 'Female', 'male' => 'Male', 'any' => 'Any gender'] as $value => $label)<option value="{{ $value }}" @selected(($formFilters['preferred_gender'] ?? '') === $value)>{{ $label }}</option>@endforeach</select></div>
                <fieldset><legend class="h6 mb-3">Your preferences</legend>@foreach ($preferences as $field => $label)<div class="form-check mb-3"><input class="form-check-input" id="{{ $field }}" type="checkbox" name="{{ $field }}" value="1" @checked($formFilters[$field] ?? false)><label class="form-check-label" for="{{ $field }}">{{ $label }}</label></div>@endforeach</fieldset>
                <p class="small-muted">Preferences use declared house rules. Quiet-environment results require a landlord's explicit declaration.</p>
                <button class="btn btn-primary w-100 mb-2" type="submit">Apply Filters</button><a class="btn btn-outline-secondary w-100" href="{{ route('properties.index') }}">Reset Filters</a>
            </details>
        </aside>
        <section class="col-lg-9" aria-label="Property results">
            <p class="small-muted mb-3" role="status">{{ $properties->total() }} {{ $properties->total() === 1 ? 'property' : 'properties' }} found</p>
            <div class="row g-3">
                @forelse ($properties as $property)
                    <div class="col-md-6 col-xl-4"><article class="card property-card h-100">
                        <img class="card-img-top property-cover" src="{{ $property->images->first()?->displayUrl() ?? asset('images/development/room.svg') }}" alt="{{ $property->images->first()?->caption ?? 'Rental property image' }}" loading="lazy">
                        <div class="card-body d-flex flex-column gap-3">
                            <div><span class="badge account-badge mb-2">{{ ucfirst($property->property_type) }}</span><h2 class="h5 text-break"><a href="{{ route('properties.show', array_merge(['property' => $property->id], $filters)) }}">{{ $property->title }}</a></h2><p class="small-muted mb-0">{{ $property->city }}, {{ $property->state }}</p></div>
                            <div><strong class="h5">RM {{ number_format((float) $property->monthly_rent, 2) }}</strong><span class="small-muted"> {{ ($property->pricing_type ?? 'fixed') === 'per_pax' ? '/ pax / month' : '/ month (fixed)' }}</span><p class="small-muted mt-2 mb-0">{{ $property->total_slots - $property->occupied_slots - $property->reserved_slots }} available slots · Total: {{ $property->total_slots }} · Occupied: {{ $property->occupied_slots }} · Reserved: {{ $property->reserved_slots }}</p></div>
                            <div class="small-muted">Liveability: @if ($liveabilities[$property->id]['overall_score'] !== null)<strong>{{ number_format($liveabilities[$property->id]['overall_score'], 2) }} / 100</strong>@else<span>Unavailable — not scored yet or incomplete/outdated detection</span>@endif</div>
                            @include('properties._match', ['matchResult' => $matches[$property->id]])
                            <a class="btn btn-sm btn-primary mt-auto" href="{{ route('properties.show', array_merge(['property' => $property->id], $filters)) }}">View Details</a>
                        </div>
                    </article></div>
                @empty
                    <div class="col-12"><div class="empty-state"><h2 class="h4">No properties match your search</h2><p class="text-secondary">Try a different location, widen your price range or remove a preference.</p><a class="btn btn-outline-secondary" href="{{ route('properties.index') }}">Reset Filters</a></div></div>
                @endforelse
            </div>
            <div class="mt-4">{{ $properties->links('pagination::bootstrap-5') }}</div>
        </section>
    </div>
</form>
@endsection

