@extends('layouts.admin')
@section('title', 'API Log Details')
@section('content')
<x-admin.page-header title="API Log Details" :subtitle="'Record #'.$record->id">
    <x-slot:actions><a class="btn btn-outline-secondary" href="{{ route('admin.api-monitoring.logs') }}">Back to usage logs</a></x-slot:actions>
</x-admin.page-header>
<section class="admin-card">
    @include('admin.api-monitoring._outcome', ['outcome' => $record->outcome])
    <dl class="row mt-3 mb-0">
        @foreach ([
            'Provider' => \App\Services\ApiUsageRecorder::PROVIDERS[$record->provider] ?? 'Unknown provider',
            'Operation' => \App\Services\ApiUsageRecorder::OPERATIONS[$record->operation][1] ?? 'Unknown operation',
            'Recorded at (MYT)' => $record->requested_at->setTimezone('Asia/Kuala_Lumpur')->format('d M Y, H:i:s'),
            'Model' => $record->model, 'HTTP status' => $record->http_status,
            'Duration' => $record->duration_ms === null ? null : number_format($record->duration_ms).' ms',
            'Input tokens' => $record->input_tokens, 'Output tokens' => $record->output_tokens, 'Total tokens' => $record->total_tokens,
            'Payment environment' => $record->environment === 'sandbox' ? 'Sandbox' : null,
        ] as $label => $value)
            <dt class="col-sm-4">{{ $label }}</dt><dd class="col-sm-8 text-break">{{ $value ?? 'Unavailable' }}</dd>
        @endforeach
    </dl>
    @if ($record->operation === 'verify_bill')
        <p class="small text-secondary mb-0 mt-3">The outcome describes the transaction lookup. Payment confirmation is recorded in Payments.</p>
    @elseif ($record->operation === 'payment_callback')
        <p class="small text-secondary mb-0 mt-3">The outcome describes the callback acknowledgement. Payment confirmation is recorded in Payments.</p>
    @elseif (str_starts_with($record->operation, 'send_'))
        <p class="small text-secondary mb-0 mt-3">A successful result means Gmail accepted the message.</p>
    @endif
</section>
@endsection
