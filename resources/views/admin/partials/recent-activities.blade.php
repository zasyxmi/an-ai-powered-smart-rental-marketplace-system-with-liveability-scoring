<section class="dashboard-section admin-card" aria-labelledby="recent-activities">
    <header class="dashboard-card-heading">
        <h2 id="recent-activities">Recent Activities</h2>
        <p>{{ $activitySubtitle ?? 'Latest marketplace events across all dates' }}</p>
    </header>
    <ul class="dashboard-recent list-unstyled mb-0">
        @forelse($activities as $event)
            @php($localTime = $event['at']->copy()->timezone('Asia/Kuala_Lumpur'))
            <li>
                <span class="dashboard-event-icon"><x-admin.icon :name="$event['icon']"/></span>
                <div class="dashboard-event-copy">
                    <div class="fw-semibold">@if($event['url'] ?? null)<a href="{{ $event['url'] }}">{{ $event['label'] }}</a>@else{{ $event['label'] }}@endif</div>
                    <div class="small text-secondary">{{ $event['reference'] }}</div>
                </div>
                <time datetime="{{ $localTime->toIso8601String() }}" title="{{ $localTime->format('d M Y, H:i:s T') }}">{{ $localTime->format('d M Y, H:i') }}</time>
            </li>
        @empty
            <li class="text-secondary">No recent activities.</li>
        @endforelse
    </ul>
</section>
