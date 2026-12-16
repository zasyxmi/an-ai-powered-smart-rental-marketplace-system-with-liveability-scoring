<p class="small-muted">Up to 10 per subcategory. Places appearing under multiple modes are shown once. Labels use Google place types and transit modes, never station names alone.</p>
@if ($transportation['places'] === [] && $transportation['status'] === 'success')
    <p class="text-secondary">No verified facilities for the selected transportation modes were found within {{ number_format(config('google-maps.nearby.radius') / 1000, 1) }} km. Try other modes; Google may not supply sufficient transit details.</p>
@endif
<div class="accordion" id="transportation-subcategories">
    @foreach ($transportation['subcategories'] as $subcategory => $group)
        @php($details = config('google-maps.exploration.transportation.'.$subcategory))
        <div class="accordion-item">
            <h5 class="accordion-header"><button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#transport-{{ $subcategory }}-results" aria-expanded="false" aria-controls="transport-{{ $subcategory }}-results">
                <span class="me-2" aria-hidden="true">{{ $details['icon'] }}</span>{{ $details['label'] }}<span class="badge text-bg-secondary ms-2">{{ count($group['places']) }}</span>
            </button></h5>
            <div class="accordion-collapse collapse" id="transport-{{ $subcategory }}-results"><div class="accordion-body">
                @if ($group['error'])<p class="text-danger">{{ $group['error'] }}</p>@endif
                @forelse ($group['places'] as $place)
                    <div class="py-2 border-bottom">
                        <strong class="d-block text-break">{{ $place['name'] }}</strong>
                        <span class="badge text-bg-light d-inline-block">{{ $place['type_label'] }}</span>
                        <span class="small d-block text-secondary text-break">{{ $place['address'] }}</span>
                        <span class="small d-block">
                            @if ($place['distance_meters'] === null)Distance unavailable
                            @elseif ($place['distance_meters'] < 1000){{ number_format($place['distance_meters'], 2) }} m
                            @else{{ number_format($place['distance_meters'] / 1000, 2) }} km
                            @endif
                        </span>
                        @foreach ($place['attributions'] ?? [] as $provider)
                            <span class="small d-block">@if ($provider['uri'])<a href="{{ $provider['uri'] }}" target="_blank" rel="noopener noreferrer">{{ $provider['provider'] }}</a>@else{{ $provider['provider'] }}@endif</span>
                        @endforeach
                    </div>
                @empty
                    <p class="small-muted">{{ $group['status'] === 'success' ? 'No verified facilities of this selected mode were found. Google transit metadata may be incomplete.' : 'Search unavailable or incomplete; this does not confirm an absence of facilities.' }}</p>
                @endforelse
                <div class="mt-3"><span translate="no" class="text-nowrap" style="font-family: sans-serif; font-size: 14px; font-weight: 400; color: #5e5e5e">Google Maps</span></div>
            </div></div>
        </div>
    @endforeach
</div>
