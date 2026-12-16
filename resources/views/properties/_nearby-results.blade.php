@if ($failed)
    <div class="alert alert-warning" role="alert">{{ $failed }} selected searches failed. Successful results are shown separately below.</div>
@endif
<p class="small-muted">Up to 10 facilities per category, nearest first. Distances are approximate straight-line distances; routes may be longer.</p>
<div class="accordion" id="customer-nearby-accordion">
    @foreach ($results as $category => $result)
        @php($details = config('google-maps.exploration.categories.'.$category))
        <div class="accordion-item">
            <h4 class="accordion-header" id="nearby-heading-{{ $category }}">
                <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#nearby-collapse-{{ $category }}" aria-expanded="false" aria-controls="nearby-collapse-{{ $category }}">
                    <span aria-hidden="true" class="me-2">{{ $details['icon'] }}</span>{{ $details['label'] }}
                    <span class="badge text-bg-secondary ms-2">{{ count($result['places']) }}</span>
                    @if ($result['status'] !== 'success')<span class="small ms-2">Incomplete</span>@endif
                </button>
            </h4>
            <div id="nearby-collapse-{{ $category }}" class="accordion-collapse collapse" aria-labelledby="nearby-heading-{{ $category }}">
                <div class="accordion-body">
                    @if ($category === 'transportation')
                        @include('properties._transportation-results', ['transportation' => $result])
                    @elseif ($result['status'] === 'failed')
                        <p class="text-danger mb-0">{{ $result['error'] }}</p>
                    @else
                        @forelse ($result['places'] as $place)
                            <div class="py-2 border-bottom">
                                <strong class="d-block text-break">{{ $place['name'] }}</strong>
                                <span class="small text-secondary text-break d-block">{{ $place['address'] }}</span>
                                <span class="small d-block">
                                    @if ($place['distance_meters'] === null)
                                        Distance unavailable
                                    @elseif ($place['distance_meters'] < 1000)
                                        {{ number_format($place['distance_meters'], 2) }} m
                                    @else
                                        {{ number_format($place['distance_meters'] / 1000, 2) }} km
                                    @endif
                                </span>
                                @foreach ($place['attributions'] ?? [] as $provider)
                                    <span class="small d-block">
                                        @if ($provider['uri'])
                                            <a href="{{ $provider['uri'] }}" target="_blank" rel="noopener noreferrer">{{ $provider['provider'] }}</a>
                                        @else
                                            {{ $provider['provider'] }}
                                        @endif
                                    </span>
                                @endforeach
                            </div>
                        @empty
                            <p class="text-secondary mb-0">No facilities found. This category was searched successfully.</p>
                        @endforelse
                        <div class="mt-3"><span translate="no" class="text-nowrap" style="font-family: sans-serif; font-size: 14px; font-weight: 400; color: #5e5e5e">Google Maps</span></div>
                    @endif
                </div>
            </div>
        </div>
    @endforeach
</div>
