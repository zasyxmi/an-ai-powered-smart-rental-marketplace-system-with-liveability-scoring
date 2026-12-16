<div class="border rounded-3 p-3 bg-light" aria-label="Preference matching">
    @if ($matchResult['selected_count'] === 0)
        <p class="small-muted mb-0">Select preferences to see your match.</p>
    @else
        @if ($matchResult['match_percentage'] === null)
            <p class="small-muted mb-0">Match Percentage unavailable: selected facility data is missing, incomplete or outdated.</p>
        @else
        @php($percentage = rtrim(rtrim(number_format($matchResult['match_percentage'], 2, '.', ''), '0'), '.'))
        <p class="fw-semibold mb-2">Match Percentage: {{ $percentage }}%</p>
        <div class="progress mb-2" role="progressbar" aria-label="Match Percentage" aria-valuenow="{{ $percentage }}" aria-valuemin="0" aria-valuemax="100">
            <div class="progress-bar bg-primary" style="width: {{ $percentage }}%"></div>
        </div>
        <p class="small-muted mb-0">{{ $matchResult['matched_count'] }} out of {{ $matchResult['selected_count'] }} preferences matched.</p>
        @endif
        @if ($showBreakdown ?? false)
            <details class="mt-3">
                <summary class="small fw-semibold">Preference matching breakdown</summary>
                <p class="small-muted mt-3">Match Percentage = matched preferences ÷ selected preferences × 100. Each selected category counts equally. This is separate from the Liveability Score.</p>
                <dl class="mb-0">
                    @foreach (array_merge(['location' => 'Location', 'budget' => 'Budget', 'gender' => 'Gender preference', 'non_smoking' => 'Non-smoking', 'pet_friendly' => 'Pet-friendly', 'student_friendly' => 'Student-friendly', 'working_adult_friendly' => 'Working adult-friendly', 'quiet_environment' => 'Quiet environment'], \App\Services\PropertyMatchingService::FACILITY_PREFERENCES) as $key => $label)
                        @if (isset($matchResult['breakdown'][$key]))
                            <dt class="small mt-2">{{ $label }}</dt>
                            <dd class="small mb-0 {{ $matchResult['breakdown'][$key]['matched'] ? 'text-success' : 'text-secondary' }}">{{ $matchResult['breakdown'][$key]['matched'] === null ? 'Unavailable' : ($matchResult['breakdown'][$key]['matched'] ? 'Matched' : 'Not Matched') }} — {{ $matchResult['breakdown'][$key]['reason'] }}</dd>
                        @endif
                    @endforeach
                </dl>
            </details>
        @endif
    @endif
</div>
