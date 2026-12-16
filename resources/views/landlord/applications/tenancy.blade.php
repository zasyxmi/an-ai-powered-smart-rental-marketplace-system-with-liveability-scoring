@extends('layouts.app')
@section('title','Prepare Monthly Tenancy')
@section('content')
@php($start = max(today()->toDateString(), $application->move_in_date->toDateString(), $application->property->available_from?->toDateString() ?? ''))
@include('landlord.partials.page-header',['heading'=>'Prepare Tenancy','description'=>'Review the monthly terms, preview the schedule, then save the proposed agreement.'])
<section class="property-panel">
<h2 class="h5">{{ $application->property->title }}</h2><p>Customer: {{ $application->tenantProfile->user->name }} · Approved application #{{ $application->id }} · {{ $application->requested_slots }} occupants</p>
<p class="small text-secondary">Propose monthly rental terms. The contractual total is informational, not an upfront payment requirement. No payment is collected before acceptance and activation.</p>
@if($errors->any())<div class="alert alert-danger" role="alert"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
<details class="mb-3"><summary>Original Application Pricing</summary>@include('properties._pricing-breakdown', ['pricing' => $applicationPricing])</details>
@if(! $application->pricing_snapshot)<p class="small text-warning">Legacy application has no recorded pricing quote. The displayed fixed-price fallback uses the current listing price; review before proposing terms.</p>@endif
<p class="small text-secondary">Agreed monthly rental below is the final total for all agreed occupants. Do not multiply it again. Any negotiated change is presented in the agreement before customer acceptance.</p>
<form method="POST" action="{{ route('landlord.tenancies.preview',$application) }}">@csrf
<div class="row g-3">
@foreach(['start_date'=>['Tenancy start date','date',$start], 'duration_months'=>['Duration (months)','number',$application->duration_months], 'monthly_rent'=>['Agreed monthly rental (MYR)','text',$applicationPricing['monthly_rent']], 'payment_due_day'=>['Monthly payment due day (1–31)','number',(int)substr($start,8,2)], 'first_payment_due_date'=>['First payment due date','date',$start]] as $key=>$field)
<div class="col-md-6"><label class="form-label" for="{{ $key }}">{{ $field[0] }}</label><input class="form-control" id="{{ $key }}" name="{{ $key }}" type="{{ $field[1] }}" value="{{ old($key,$proposal[$key] ?? $field[2]) }}" required></div>
@endforeach
<div class="col-md-6"><label class="form-label" for="payment_frequency_display">Payment frequency</label><input id="payment_frequency_display" class="form-control" value="Monthly · MYR" readonly></div>
</div>
<p class="small text-secondary mt-3">Full monthly charges, no prorating. Rental periods run from each anniversary to the day before the next, clamped for shorter months. Due days are clamped to the last day of shorter months. First payment due date must be the first selected due day on or after tenancy start.</p>
<button class="btn btn-outline-primary" type="submit">Calculate Schedule Preview</button>
@if($proposal)
<div class="mt-4"><p>Tenancy end date: <strong>{{ $proposal['end_date'] }}</strong></p><p>Monthly rental: <strong>RM {{ $proposal['monthly_rent'] }}</strong></p><p>Total contractual rental: <strong>RM {{ $proposal['total_contractual_rent'] }}</strong> across {{ $proposal['duration_months'] }} months — not payable upfront.</p>
<div class="table-responsive"><table class="table table-sm"><thead><tr><th>Month</th><th>Rental period (inclusive)</th><th>Due date</th><th>Monthly charge (MYR)</th><th>Status</th></tr></thead><tbody>@foreach($proposal['schedule'] as $row)<tr><td>{{ $row['billing_sequence'] }}</td><td>{{ $row['period_start'] }} – {{ $row['period_end'] }}</td><td>{{ $row['due_date'] }}</td><td>{{ $row['amount_due'] }}</td><td>Scheduled</td></tr>@endforeach</tbody></table></div>
<button class="btn btn-primary" type="submit" formaction="{{ route('landlord.tenancies.store',$application) }}">Save Proposed Tenancy</button></div>
@endif
</form><a class="btn btn-link mt-3" href="{{ route('landlord.applications.show',$application) }}">Back to Application</a>
</section>
@endsection

