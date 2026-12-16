@extends('layouts.admin')
@section('title', $section === 'errors' ? 'Recent API Errors' : 'API Usage Logs')
@section('content')
<x-admin.page-header :title="$section === 'errors' ? 'Recent API Errors' : 'API Usage Logs'" subtitle="Sanitized request metadata and recorded outcomes."/>
@include('admin.api-monitoring._navigation')
@if ($categories)
    <section class="admin-card mb-4">
        <h2 class="h6">Recorded errors in this period</h2>
        <div class="d-flex flex-wrap gap-2">
            @foreach ($categories as $outcome => $total)
                <a class="btn btn-sm btn-outline-secondary" href="{{ route('admin.api-monitoring.logs', ['section' => 'errors', 'outcome' => $outcome] + $period->filters()) }}">
                    {{ ucfirst(str_replace('_', ' ', $outcome)) }} · {{ number_format($total) }}
                </a>
            @endforeach
        </div>
    </section>
@endif
@php
    $options = [
        'provider' => ['Provider', \App\Services\ApiUsageRecorder::PROVIDERS],
        'operation' => ['Operation', array_map(static fn ($operation) => $operation[1], \App\Services\ApiUsageRecorder::OPERATIONS)],
        'outcome' => ['Outcome', array_combine(\App\Services\ApiUsageRecorder::OUTCOMES, array_map(static fn ($outcome) => ucfirst(str_replace('_', ' ', $outcome)), \App\Services\ApiUsageRecorder::OUTCOMES))],
        'environment' => ['Payment environment', ['sandbox' => 'Sandbox']],
        'sort' => ['Sort by', ['newest' => 'Newest first', 'oldest' => 'Oldest first', 'longest' => 'Longest duration', 'shortest' => 'Shortest duration']],
        'per_page' => ['Rows per page', [10 => '10', 25 => '25', 50 => '50']],
    ];
    $default = ['sort' => 'newest', 'per_page' => 25];
@endphp
<form method="GET" action="{{ route('admin.api-monitoring.logs') }}" class="admin-card mb-4">
    @if ($section === 'errors') <input type="hidden" name="section" value="errors"> @endif
    <div class="row g-3 align-items-end">
        @include('admin.api-monitoring._dates')
        @foreach ($options as $field => [$label, $choices])
            <div class="col-12 col-sm-6 col-xl-3">
                <label for="{{ $field }}" class="form-label">{{ $label }}</label>
                <select name="{{ $field }}" id="{{ $field }}" class="form-select">
                    @if (! isset($default[$field])) <option value="">All</option> @endif
                    @foreach ($choices as $value => $name)
                        <option value="{{ $value }}" @selected((string) ($filters[$field] ?? $default[$field] ?? '') === (string) $value)>{{ $name }}</option>
                    @endforeach
                </select>
            </div>
        @endforeach
        @foreach (['record_id' => ['Log ID', 1, PHP_INT_MAX], 'http_status' => ['HTTP status', 100, 599], 'min_ms' => ['Minimum duration (ms)', 0, 4294967295], 'max_ms' => ['Maximum duration (ms)', 0, 4294967295]] as $field => [$label, $min, $max])
            <div class="col-6 col-xl-3">
                <label for="{{ $field }}" class="form-label">{{ $label }}</label>
                <input id="{{ $field }}" name="{{ $field }}" type="number" min="{{ $min }}" max="{{ $max }}" value="{{ old($field, $filters[$field] ?? '') }}" class="form-control">
            </div>
        @endforeach
    </div>
    @if ($errors->any()) <p class="text-danger small mt-3 mb-0" role="alert">{{ $errors->first() }}</p> @endif
    <div class="d-flex flex-wrap gap-2 mt-3">
        <button class="btn btn-primary" type="submit">Apply filters</button>
        <a class="btn btn-outline-secondary" href="{{ route('admin.api-monitoring.logs', $section === 'errors' ? ['section' => 'errors'] : []) }}">Reset filters</a>
    </div>
</form>
@if (! $available)
    <p class="admin-card">Monitoring storage is unavailable. Apply the API usage migration to start recording activity.</p>
@elseif ($records->isEmpty())
    <p class="admin-card">No {{ $section === 'errors' ? 'errors' : 'activity' }} recorded for these filters.</p>
@else
    <section class="admin-card">
        <p class="small text-secondary">{{ number_format($records->total()) }} matching records · {{ $period->label() }}</p>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0" aria-label="API usage records">
                <thead><tr><th scope="col">Time (MYT)</th><th scope="col">Provider and operation</th><th scope="col">Outcome</th><th scope="col">HTTP</th><th scope="col">Duration</th><th scope="col">Tokens</th><th scope="col">Details</th></tr></thead>
                <tbody>
                    @foreach ($records as $record)
                        <tr>
                            <td>{{ $record->requested_at->setTimezone('Asia/Kuala_Lumpur')->format('d M Y, H:i:s') }}</td>
                            <td>
                                <strong>{{ \App\Services\ApiUsageRecorder::PROVIDERS[$record->provider] ?? 'Unknown provider' }}</strong>
                                <div class="small text-secondary">{{ \App\Services\ApiUsageRecorder::OPERATIONS[$record->operation][1] ?? 'Unknown operation' }}{{ $record->environment === 'sandbox' ? ' · Sandbox' : '' }}</div>
                            </td>
                            <td>@include('admin.api-monitoring._outcome', ['outcome' => $record->outcome])</td>
                            <td>{{ $record->http_status ?? '—' }}</td>
                            <td>{{ $record->duration_ms === null ? '—' : number_format($record->duration_ms).' ms' }}</td>
                            <td>{{ $record->total_tokens === null ? '—' : number_format($record->total_tokens) }}</td>
                            <td><a href="{{ route('admin.api-monitoring.show', $record->id) }}" aria-label="View API log {{ $record->id }}">View</a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="mt-3">{{ $records->onEachSide(1)->links('pagination::bootstrap-5') }}</div>
    </section>
@endif
@endsection
