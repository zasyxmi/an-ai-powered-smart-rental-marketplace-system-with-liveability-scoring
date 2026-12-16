@extends('layouts.app')
@section('title','Rental Bill Details')
@section('content')
<a href="{{ route('tenant.tenancies.show',$tenancy) }}#monthly-bills">Back to Tenancy #{{ $tenancy->id }}</a>
<section class="property-panel mt-3"><div class="d-flex flex-wrap gap-2 justify-content-between align-items-start"><div><p class="eyebrow">Monthly rental payment</p><h1 class="h3">Rental Bill #{{ $tenancy->id }}-{{ $row['bill']->billing_sequence }}</h1><p>{{ $tenancy->agreement_snapshot['property']['title'] ?? $tenancy->property?->title }}</p></div><span class="badge text-bg-{{ match($paymentView['label']) {'Paid'=>'success','Overdue'=>'danger','Due Today','Due Soon','Payment Processing'=>'warning',default=>'secondary'} }}">{{ $paymentView['label'] }}</span></div>
<p class="tenant-rent-amount">{{ $row['bill']->currency === 'MYR' ? 'RM' : $row['bill']->currency }} {{ $row['remaining'] }}</p><p class="text-secondary">Remaining balance · Due {{ $row['bill']->due_date->format('d M Y') }}</p>
<dl class="row"><dt class="col-sm-4">Rental period</dt><dd class="col-sm-8">{{ $row['bill']->period_start->toDateString() }} to {{ $row['bill']->period_end->toDateString() }}</dd><dt class="col-sm-4">Due date</dt><dd class="col-sm-8">{{ $row['bill']->due_date->toDateString() }} (Asia/Kuala_Lumpur)</dd><dt class="col-sm-4">Amount due</dt><dd class="col-sm-8">{{ $row['bill']->currency }} {{ $row['amount'] }}</dd><dt class="col-sm-4">Confirmed rental paid</dt><dd class="col-sm-8">{{ $row['confirmed'] }}</dd><dt class="col-sm-4">Remaining bill amount</dt><dd class="col-sm-8">{{ $row['remaining'] }}</dd></dl>
@if(!$row['eligible'])<p class="alert alert-info">This bill is unavailable for payment. Check the tenancy status or contact support.</p>@elseif($row['future'] && $row['checkout_eligible'])<p class="alert alert-info">You can pay this bill before its due date.</p>@endif
@if(!$paymentView['can_pay'])<p class="text-secondary">{{ $paymentView['reason'] }}</p>@endif
@include('customer.tenancies._checkout')
<details class="mt-4"><summary>Recorded payment details</summary><dl class="row mt-3"><dt class="col-sm-4">Display status</dt><dd class="col-sm-8">{{ $row['label'] }}</dd><dt class="col-sm-4">Stored schedule status</dt><dd class="col-sm-8">{{ ucfirst($row['bill']->status) }}</dd></dl></details>
</section>
@endsection
