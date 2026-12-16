@if($application->property)
<div class="d-flex gap-3 align-items-start mb-3">
<img class="rounded flex-shrink-0" style="width:80px;height:65px;object-fit:cover" src="{{ $application->property->images->first()?->displayUrl() ?? asset('images/development/room.svg') }}" alt="Property thumbnail" loading="lazy">
<div><h2 class="h5 text-break">{{ $application->property->title }}</h2><p class="small mb-1">{{ $application->property->city }}, {{ $application->property->state }}</p><p class="small mb-1">Current listing: RM {{ number_format((float)$application->property->monthly_rent,2) }} {{ ($application->property->pricing_type ?? 'fixed') === 'per_pax' ? '/ pax / month' : '/ month (fixed)' }}</p><a class="btn btn-sm btn-outline-primary" href="{{ route('properties.show',$application->property) }}">View Property</a></div>
</div>
@else
<p class="text-secondary">This property is no longer publicly available. Your application history is still available.</p>
@endif
