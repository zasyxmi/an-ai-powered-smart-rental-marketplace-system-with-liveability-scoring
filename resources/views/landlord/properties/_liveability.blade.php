<section class="property-panel mb-4">
    <h2 class="h5">Liveability Score</h2>
    @php
        $scoreRecord = $property->liveabilityScoreRecord;
        $isCurrent = $scoreRecord && $scoreRecord->calculation_version === \App\Services\LiveabilityScoreService::VERSION && $scoreRecord->calculated_at !== null;
    @endphp
    @if ($isCurrent && $scoreRecord->overall_score !== null && $property->liveability_score !== null)
        <p class="h3">{{ number_format((float) $scoreRecord->overall_score, 2) }} / 100</p>
    @else
        <p class="text-secondary">Liveability Score unavailable. Detect nearby facilities to update the score.</p>
    @endif
    @if ($isCurrent)
        <dl class="row">
            @foreach (\App\Services\LiveabilityScoreService::WEIGHTS as $category => $weight)
                <dt class="col-sm-5">{{ ucfirst($category) }} ({{ $weight }}%)</dt>
                <dd class="col-sm-7">
                    @if (($scoreRecord->category_scores[$category] ?? null) !== null)
                        {{ $scoreRecord->category_scores[$category] }} / 100
                    @else
                        Unavailable — {{ match ($scoreRecord->calculation_details['category_statuses'][$category] ?? '') {
                            'failed' => 'API search failed', 'missing_distance' => 'missing or invalid distance', default => 'incomplete detection'
                        } }}
                    @endif
                </dd>
            @endforeach
        </dl>
    @endif
    <p class="small-muted mb-0">Based on nearest straight-line distances and category weights. Separate from tenant Match Percentage.</p>
</section>
