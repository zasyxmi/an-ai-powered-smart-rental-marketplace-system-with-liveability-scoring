@extends('layouts.app')
@section('title', 'Nearby Facilities')
@section('content')
@include('landlord.properties._navigation')
@include('landlord.partials.page-header',['heading'=>'Nearby Facilities','description'=>'Review the results of your requested facility search. No search is started by workspace navigation.'])
<p class="text-secondary">{{ $property->title }} · {{ config('google-maps.nearby.radius') }} metre search radius</p>
<a class="btn btn-outline-secondary mb-4" href="{{ route('landlord.properties.show', $property) }}">Back to Property</a>
@if ($failed)
    <div class="alert alert-warning" role="alert">{{ $failed }} categories failed. Existing associations for failed categories were preserved. Counts below include successful searches only.</div>
@endif
<p class="fw-semibold">{{ array_sum(array_map(fn ($result) => count($result['places']), $results)) }} facilities detected across {{ count($results) - $failed }} successful categories.</p>
<p class="small-muted">Some facilities appear in multiple categories. Reloading runs a new search.</p>
<p class="small-muted">Distances are approximate straight-line distances, not walking or driving routes.</p>
@foreach ($results as $category => $result)
    <section class="property-panel mb-4">
        <h2 class="h5">{{ ucfirst($category) }} @if ($result['status'] === 'success')<span class="badge text-bg-secondary">{{ count($result['places']) }}</span>@endif</h2>
        @if ($result['status'] === 'failed')
            <p class="text-danger mb-0">{{ $result['error'] }}</p>
        @else
            @forelse ($result['places'] as $place)
                <div class="border-bottom py-3"><h3 class="h6 text-break">{{ $place['name'] }}</h3><p class="text-secondary text-break mb-0">{{ $place['address'] }}</p>
                    <p class="small-muted mb-0">
                        @if ($place['distance_meters'] === null)
                            Distance unavailable: missing or invalid coordinates.
                        @elseif ($place['distance_meters'] < 1000)
                            {{ number_format($place['distance_meters'], 2) }} m
                        @else
                            {{ number_format($place['distance_meters'] / 1000, 2) }} km
                        @endif
                    </p>
                </div>
            @empty
                <p class="text-secondary">No facilities found in this category. The search completed successfully.</p>
            @endforelse
            <div class="mt-3"><span translate="no" class="text-nowrap" style="font-family: sans-serif; font-size: 14px; font-weight: 400; color: #5e5e5e">Google Maps</span></div>
        @endif
    </section>
@endforeach
@include('landlord.properties._nearby-action')
@endsection

