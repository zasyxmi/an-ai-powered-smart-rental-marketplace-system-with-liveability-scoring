@extends('layouts.admin')
@section('title', 'AI and API Monitoring')
@section('content')
<x-admin.page-header title="AI and API Monitoring" subtitle="Recorded server-side integration activity."/>
@include('admin.api-monitoring._navigation')

<form method="GET" action="{{ route('admin.api-monitoring.index') }}" class="admin-card mb-4">
    @if ($section === 'ai') <input type="hidden" name="section" value="ai"> @endif
    <div class="row g-3 align-items-end">
        @include('admin.api-monitoring._dates')
        <div class="col"><button class="btn btn-primary" type="submit">Apply</button></div>
    </div>
    @if ($errors->any()) <p class="text-danger small mt-3 mb-0" role="alert">{{ $errors->first() }}</p> @endif
</form>

@if (! $available)
    <div class="admin-card" role="status">Monitoring storage is unavailable. Apply the API usage migration to start recording activity.</div>
@else
    @php
        $summary = $data['statistics'];
        $tokens = $data['tokens'];
        $charts = [];
        $duration = static fn ($value) => $value === null ? 'Unavailable' : number_format((float) $value).' ms';
        $count = static fn ($value) => $value === null ? 'Unavailable' : number_format((float) $value);
        $rate = static fn ($part, $all) => $all ? number_format(100 * $part / $all, 1).'%' : 'Unavailable';
    @endphp
    <p class="text-secondary small">{{ $period->label() }} · Outbound operations unless labelled otherwise</p>
    @if (! $summary->recorded)
        <p class="admin-card mb-4">No outbound activity was recorded for this period. Coverage starts when monitoring is enabled.</p>
    @endif
    <div class="row g-3 mb-4">
        @php
            $metrics = $section === 'ai' ? [
                'Recorded AI operations' => $summary->ai ?? 0, 'Recorded input tokens' => $count($tokens->input),
                'Recorded output tokens' => $count($tokens->output), 'Recorded total tokens' => $count($tokens->total),
            ] : [
                'Recorded operations' => $summary->recorded, 'Successful' => $summary->successful ?? 0,
                'Failed or inconclusive' => $summary->recorded - $summary->successful,
                'Recorded success rate' => $rate($summary->successful, $summary->recorded),
                'Average request duration' => $duration($summary->average_ms), 'Recorded AI operations' => $summary->ai ?? 0,
            ];
        @endphp
        @foreach ($metrics as $label => $value)
            <div class="col-6 col-lg-4 col-xl"><div class="admin-card h-100">
                <div class="small text-secondary">{{ $label }}</div>
                <div class="h5 mb-0 mt-1 text-break">{{ $value }}</div>
            </div></div>
        @endforeach
    </div>

    @if ($section === 'overview')
        <section class="admin-card mb-4">
            <h2 class="h5">Provider activity</h2>
            <div class="table-responsive"><table class="table table-sm align-middle mb-0">
                <thead><tr><th scope="col">Provider</th><th scope="col">Recorded</th><th scope="col">Successful</th><th scope="col">Failed or inconclusive</th><th scope="col">Success rate</th><th scope="col">Average</th><th scope="col">Latest in period (MYT)</th></tr></thead>
                <tbody>
                    @foreach (\App\Services\ApiUsageRecorder::PROVIDERS as $provider => $label)
                        @php $row = $data['providers']->get($provider); @endphp
                        <tr>
                            <th scope="row">{{ $label }}</th>
                            <td>{{ $row->recorded ?? 0 }}</td>
                            <td>{{ $row->successful ?? 0 }}</td>
                            <td>{{ ($row->recorded ?? 0) - ($row->successful ?? 0) }}</td>
                            <td>{{ $rate($row->successful ?? 0, $row->recorded ?? 0) }}</td>
                            <td>{{ $duration($row->average_ms ?? null) }}</td>
                            <td>
                                @if ($row)
                                    {{ \Carbon\CarbonImmutable::parse($row->last_activity, 'UTC')->setTimezone('Asia/Kuala_Lumpur')->format('d M Y, H:i') }}
                                    @include('admin.api-monitoring._outcome', ['outcome' => $data['recentOutcomes'][$provider] ?? 'unknown'])
                                @else
                                    No activity recorded
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table></div>
        </section>
        <div class="row g-3 mb-4">
            <section class="col-lg-6"><div class="admin-card h-100">
                <h2 class="h5">Request performance</h2>
                <dl class="row mb-0">
                    @foreach (['Fastest' => $duration($summary->fastest_ms), 'Slowest' => $duration($summary->slowest_ms), 'Timeouts' => $summary->timeouts ?? 0, 'Rate limits' => $summary->rate_limits ?? 0] as $label => $value)
                        <dt class="col-8">{{ $label }}</dt><dd class="col-4 text-end">{{ $value }}</dd>
                    @endforeach
                </dl>
            </div></section>
            <section class="col-lg-6"><div class="admin-card h-100">
                <h2 class="h5">Incoming ToyyibPay callbacks</h2>
                <p class="small text-secondary">Sandbox callback acknowledgements are separate from outbound verification lookups.</p>
                <dl class="row mb-0">
                    <dt class="col-8">Acknowledged</dt><dd class="col-4 text-end">{{ $data['callbacks']->get('callback_acknowledged', 0) }}</dd>
                    <dt class="col-8">Rejected or inconclusive</dt><dd class="col-4 text-end">{{ $data['callbacks']->get('callback_rejected', 0) }}</dd>
                </dl>
            </div></section>
        </div>
    @else
        <div class="row g-3 mb-4">
            <section class="col-lg-6"><div class="admin-card h-100">
                <h2 class="h5">Ask AI pathways</h2>
                <dl class="row mb-0">
                    <dt class="col-9">Structured RAG · DeepSeek</dt><dd class="col-3 text-end">{{ $data['pathways']->get('chat_completion', 0) }}</dd>
                    <dt class="col-9">Google Maps Grounding</dt><dd class="col-3 text-end">{{ $data['pathways']->get('grounded_search', 0) }}</dd>
                </dl>
                <p class="small text-secondary mb-0">Counts reflect external calls. One Ask AI interaction can make zero or more calls.</p>
            </div></section>
            <section class="col-lg-6"><div class="admin-card h-100">
                <h2 class="h5">DeepSeek token coverage</h2>
                <p class="mb-1">{{ $tokens->covered }} of {{ $tokens->requests }} operations reported token metadata · {{ $rate($tokens->covered, $tokens->requests) }}</p>
                <p class="mb-0">Average total tokens {{ $count($tokens->average) }} across {{ $tokens->samples }} recorded totals.</p>
            </div></section>
        </div>
    @endif

    @php
        $series = $section === 'ai' ? ['input_tokens' => 'DeepSeek input tokens', 'output_tokens' => 'DeepSeek output tokens']
            : ['recorded' => 'Recorded operations', 'successful' => 'Successful operations', 'failed' => 'Failed or inconclusive operations'];
        foreach ($series as $key => $label) {
            $points = $data['trend']->map(fn ($row) => $key === 'failed' ? $row->recorded - $row->successful : $row->{$key});
            if ($points->contains(fn ($point) => $point !== null)) {
                $charts[$key] = ['label' => $label, 'keys' => $data['trend']->pluck('bucket')->all(),
                    'values' => $points->map(fn ($point) => $point === null ? null : (int) $point)->all(), 'line' => true];
            }
        }
        if ($section === 'overview' && $data['providers']->isNotEmpty()) {
            $labels = \App\Services\ApiUsageRecorder::PROVIDERS;
            $keys = $data['providers']->keys();
            $charts['provider-volume'] = ['label' => 'Operations by provider', 'keys' => $keys->map(fn ($key) => $labels[$key] ?? $key)->all(),
                'values' => $keys->map(fn ($key) => (int) $data['providers'][$key]->recorded)->all(), 'line' => false];
            $charts['provider-duration'] = ['label' => 'Average duration by provider (ms)', 'keys' => $charts['provider-volume']['keys'],
                'values' => $keys->map(fn ($key) => $data['providers'][$key]->average_ms === null ? null : (int) round($data['providers'][$key]->average_ms))->all(), 'line' => false];
        }
        if ($section === 'ai' && $data['pathways']->isNotEmpty()) {
            $charts['pathways'] = ['label' => 'External operations by AI pathway', 'keys' => ['DeepSeek RAG', 'Google Maps Grounding'],
                'values' => [(int) $data['pathways']->get('chat_completion', 0), (int) $data['pathways']->get('grounded_search', 0)], 'line' => false];
        }
    @endphp
    @if ($charts)
        <section class="admin-card mb-4">
            <h2 class="h5">{{ $section === 'ai' ? 'Recorded token trends' : 'Usage trends' }}</h2>
            <p class="small text-secondary">Active periods in Malaysia time · up to the latest 120 periods</p>
            <div class="row g-3">
                @foreach ($charts as $key => $chart)
                    <article class="col-12 col-xl-6">
                        <h3 class="h6">{{ $chart['label'] }}</h3>
                        <div style="height:225px" hidden><canvas data-analytics-chart="{{ $key }}" role="img" aria-label="{{ $chart['label'] }}. Exact counts follow."></canvas></div>
                        <details class="mt-2"><summary>View exact counts</summary>
                            <div class="table-responsive"><table class="table table-sm" aria-label="{{ $chart['label'] }}">
                                <thead><tr><th scope="col">Period</th><th scope="col" class="text-end">Count</th></tr></thead>
                                <tbody>@foreach ($chart['keys'] as $offset => $bucket)
                                    <tr><th scope="row">{{ $bucket }}</th><td class="text-end">{{ $count($chart['values'][$offset]) }}</td></tr>
                                @endforeach</tbody>
                            </table></div>
                        </details>
                    </article>
                @endforeach
            </div>
        </section>
        <script id="admin-analytics-data" type="application/json">{!! \Illuminate\Support\Js::encode($charts) !!}</script>
        @push('scripts')<script type="module" src="{{ asset('build/admin-financial/admin-financial-charts.js') }}"></script>@endpush
    @endif
    <p class="small text-secondary">Coverage begins when monitoring is enabled. Browser Maps usage, quotas and billing require provider-side reporting. Gmail success means provider acceptance. ToyyibPay activity is Sandbox.</p>
@endif
@endsection
