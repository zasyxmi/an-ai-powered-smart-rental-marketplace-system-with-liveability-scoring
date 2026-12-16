<section class="property-panel">
    @php($liveability = $liveability ?? ['overall_score' => null, 'categories' => array_fill_keys(array_keys(\App\Services\LiveabilityScoreService::WEIGHTS), ['score' => null, 'status' => 'unavailable', 'distance_meters' => null])])
    <h2 class="h5">Liveability Score</h2>
    @if ($liveability['overall_score'] !== null)
        <p class="display-6 mb-2">{{ number_format($liveability['overall_score'], 2) }}<span class="small-muted"> / 100</span></p>
        <div class="progress mb-3" role="progressbar" aria-label="Liveability Score" aria-valuenow="{{ $liveability['overall_score'] }}" aria-valuemin="0" aria-valuemax="100"><div class="progress-bar" style="width: {{ $liveability['overall_score'] }}%"></div></div>
    @else
        <p class="small-muted">Liveability Score unavailable. Detection may be incomplete or outdated.</p>
    @endif
    <details><summary class="h6">Category scores and nearest facilities</summary>
        <dl class="mt-3 mb-0">
            @foreach (\App\Services\LiveabilityScoreService::WEIGHTS as $category => $weight)
                @php($data = $liveability['categories'][$category])
                <dt class="small">{{ ucfirst($category) }} ({{ $weight }}%)</dt>
                <dd class="small">
                    {{ $data['score'] === null ? 'Unavailable' : $data['score'].' / 100' }}
                    @if ($data['distance_meters'] !== null)
                        · Nearest: {{ number_format($data['distance_meters'], 2) }} m
                    @elseif ($data['status'] === 'none_within_radius')
                        · No facility within 5,000 m after successful detection
                    @else
                        · Distance unavailable
                    @endif
                </dd>
            @endforeach
        </dl>
        <p class="small-muted mb-0">Facility locations supplied by <span translate="no" class="text-nowrap" style="font-family: sans-serif; font-size: 14px; font-weight: 400; color: #5e5e5e">Google Maps</span>. Distances and scores are calculated by Smart Rental.</p>
    </details>
    <p class="small-muted mt-3 mb-0">Distances are straight-line estimates, not walking or driving routes. Match Percentage reflects your preferences.</p>
</section>

