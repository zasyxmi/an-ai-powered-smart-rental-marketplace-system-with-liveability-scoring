@extends('layouts.admin')
<?php
    $transaction = $kind === 'transactions';
    $billRef = $bill ? $bill->rental_id.'-'.$bill->billing_sequence : null;
    $title = $transaction ? 'Transaction Details' : 'Rental Bill '.$billRef;
    $date = fn ($value) => $value?->copy()->timezone('Asia/Kuala_Lumpur')->format('d M Y, H:i') ?? 'Unavailable';
    $labels = \App\Services\Payments\PaymentHistoryService::LABELS;
    $status = $transaction ? ($labels[$attempt->status] ?? $attempt->status) : ucfirst($bill->status);
?>
@section('title',$title)
@section('content')
<x-admin.page-header :title="$title"/>
@include('admin.payments._navigation')
<div class="row g-3 mb-4">
    <section class="col-lg-7"><div class="admin-card h-100">
        <h2 class="h5">{{ $transaction ? 'Payment attempt' : 'Bill overview' }}</h2>
        @if ($transaction)
            <p class="text-break fw-semibold">{{ $attempt->transaction_reference }}</p>
            <dl class="row">
                <dt class="col-6">Attempt amount</dt><dd class="col-6">{{ $attempt->currency }} {{ $money->money($attempt->amount_minor) }}</dd>
                <dt class="col-6">Recorded attempt status</dt><dd class="col-6">{{ $status }}</dd>
                <dt class="col-6">Gateway</dt><dd class="col-6">{{ ucfirst($attempt->provider) }}</dd>
                <dt class="col-6">Environment</dt><dd class="col-6">{{ $attempt->environment === 'sandbox' ? 'Sandbox · Demo' : 'Unsupported or unknown' }}</dd>
                <dt class="col-6">Recognized verified credit</dt><dd class="col-6">{{ $verified ? $attempt->currency.' '.$money->money($attempt->amount_minor) : 'Unavailable' }}</dd>
                <dt class="col-6">Recorded service fee</dt><dd class="col-6">{{ $allocation ? 'MYR '.$money->money($allocation['commission_minor']) : 'Unavailable' }}</dd>
                <dt class="col-6">Expected landlord allocation</dt><dd class="col-6">{{ $allocation ? 'MYR '.$money->money($allocation['landlord_minor']) : 'Unavailable' }}</dd>
                <dt class="col-6">Eligible receipt reference</dt><dd class="col-6 text-break">{{ $reference ?? 'Unavailable' }}</dd>
            </dl>
            @if ($failure)<p class="small text-secondary">{{ $failure }}</p>@endif
            @if ($reference)<p class="small text-secondary mb-0">Demo Receipt — No actual funds transferred.</p>
            @elseif ($attempt->environment === 'sandbox')<p class="small text-secondary mb-0">Demo payment. No actual funds transferred.</p>@endif
            @if($allocation)<p class="small text-secondary mb-0">Expected allocation represents a recorded calculation. Landlord payout is disabled.</p>@endif
        @else
            <p><span class="badge text-bg-light">{{ $status }}</span> {{ $balance['state'] ?? 'Balance unavailable' }}</p>
        @endif
    </div></section>
    <section class="col-lg-5"><div class="admin-card h-100">
        <h2 class="h5">Rental context</h2>
        @if ($rental)
            <p><a href="{{ route('admin.tenancies.show',$rental) }}">Tenancy #{{ $rental->id }}</a>
                @if($rental->monthly_rent !== null) · Agreed {{ $rental->currency ?? 'MYR' }} {{ $rental->monthly_rent }} per month @endif
            </p>
            @if($rental->property)<p class="text-break"><a href="{{ route('admin.properties.show',$rental->property) }}">{{ $rental->property->title }}</a></p>@endif
            @foreach (['Tenant'=>$rental->customer,'Landlord'=>$rental->landlord] as $label=>$person)
                <p class="text-break">{{ $label }} · @if($person && in_array($person->role,\App\Models\User::MARKETPLACE_ROLES,true))<a href="{{ route('admin.users.show',$person) }}">{{ $person->name }}</a>@else Unavailable @endif</p>
            @endforeach
        @endif
        @if ($bill)
            @if($transaction)<p><a href="{{ route('admin.payments.bills.show',$bill) }}">Rental bill {{ $billRef }}</a> · {{ ucfirst($bill->status) }}</p>@endif
            <dl class="row mb-0">
                <dt class="col-6">Billing period</dt><dd class="col-6">{{ $bill->period_start?->toDateString() }} to {{ $bill->period_end?->toDateString() }}</dd>
                <dt class="col-6">Due date</dt><dd class="col-6">{{ $bill->due_date?->toDateString() }}</dd>
                <dt class="col-6">Billed amount</dt><dd class="col-6">{{ $bill->currency }} {{ $bill->amount_due }}</dd>
                <dt class="col-6">Recognized bill credits</dt><dd class="col-6">{{ $balance ? $bill->currency.' '.$balance['confirmed'] : 'Unavailable' }}</dd>
                <dt class="col-6">Remaining balance</dt><dd class="col-6">{{ $balance ? $bill->currency.' '.$balance['remaining'] : 'Unavailable' }}</dd>
                @if (($balance['state'] ?? null) === 'Overdue')<dt class="col-6">Overdue amount</dt><dd class="col-6">{{ $bill->currency }} {{ $balance['remaining'] }}</dd>@endif
            </dl>
        @else <p class="mb-0">Related bill unavailable.</p>@endif
    </div></section>
</div>
@if($transaction)
    <section class="admin-card mb-4">
        <h2 class="h5">Recorded verification evidence</h2>
        @if ($evidence->isEmpty())
            <p class="mb-0">No provider evidence has been recorded for this attempt.</p>
        @else
            <div class="table-responsive"><table class="table mb-0">
                <thead><tr><th>Provider result</th><th>Reference matched</th><th>Amount matched</th><th>Review flag</th><th>Evidence recorded (MYT)</th></tr></thead>
                <tbody>@foreach($evidence as $proof)
                    <tr><td>{{ match ((string)$proof->provider_status) {'1'=>'Success reported','2'=>'Pending reported','3'=>'Failure reported',default=>'Other or unavailable'} }}</td>
                        <td>{{ $proof->reference_matches === null ? 'Unavailable' : ($proof->reference_matches ? 'Yes' : 'No') }}</td>
                        <td>{{ $proof->amount_minor === null ? 'Unavailable' : ($proof->amount_minor === $attempt->amount_minor ? 'Yes' : 'No') }}</td>
                        <td>{{ $proof->review_reason ? 'Needs review' : 'Clear' }}</td><td>{{ $date($proof->created_at) }}</td></tr>
                @endforeach</tbody>
            </table></div>
        @endif
        <p class="small text-secondary mt-2 mb-0">Callback validation is recorded in operational logs. This page displays persisted provider evidence and locally recognized credit.</p>
    </section>
    <section class="admin-card">
        <h2 class="h5">Recorded milestones (Malaysia)</h2>
        <?php
            $milestones = collect(['Attempt initiated'=>$attempt->initiated_at,'Provider dispatch claimed'=>$attempt->provider_dispatched_at,
                'Verification timestamp recorded'=>$attempt->verified_at,'Verified payment recorded'=>$verified ? $attempt->paid_at : null])->filter()->sortBy(fn ($at) => $at->getTimestamp());
        ?>
        <ol class="mb-0">@forelse($milestones as $label=>$at)<li>{{ $label }} · {{ $date($at) }}</li>@empty<li>No dated milestones recorded.</li>@endforelse</ol>
    </section>
@else
    <section class="admin-card mb-4">
        <h2 class="h5">Recent payment attempts</h2>
        <div class="table-responsive"><table class="table mb-0"><thead><tr><th>Reference</th><th>Amount</th><th>Attempt status</th><th>Verification</th><th>Receipt reference</th></tr></thead>
            <tbody>@forelse ($attempts as $row)
                <tr><td class="text-break"><a href="{{ route('admin.payments.transactions.show',$row) }}">{{ $row->transaction_reference }}</a></td>
                    <td>{{ $row->currency }} {{ $money->money($row->amount_minor) }}</td><td>{{ $labels[$row->status] ?? $row->status }}</td>
                    <td>{{ $verifiedIds->has($row->id) ? 'Verified credit' : 'No verified credit' }}</td><td class="text-break">{{ $references[$row->id] ?? '—' }}</td></tr>
            @empty<tr><td colspan="5">No payment attempts recorded.</td></tr>@endforelse</tbody>
        </table></div>
        @if($attempts->isNotEmpty())<a class="d-inline-block mt-2" href="{{ route('admin.payments.transactions.index',['q'=>$billRef]) }}">View all attempts for this bill</a>@endif
    </section>
    <section class="admin-card">
        <h2 class="h5">Recent reminder deliveries</h2>
        <p class="small text-secondary">Gmail acceptance records a provider response. Inbox delivery is unconfirmed.</p>
        <div class="table-responsive"><table class="table mb-0"><thead><tr><th>Stage</th><th>Channel</th><th>Status</th><th>Recorded (MYT)</th><th>Send started (MYT)</th><th>Accepted (MYT)</th><th>Attempts</th><th>Outcome</th></tr></thead>
            <tbody>@forelse($reminders as $row)<tr>@foreach(array_slice($row['cells'],2) as $cell)<td>{{ $cell }}</td>@endforeach</tr>
            @empty<tr><td colspan="8">No reminder deliveries recorded.</td></tr>@endforelse</tbody>
        </table></div>
        @if($reminders->isNotEmpty())<a class="d-inline-block mt-2" href="{{ route('admin.payments.reminders.index',['q'=>$billRef]) }}">View all deliveries for this bill</a>@endif
    </section>
@endif
@endsection
