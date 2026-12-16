@extends('layouts.app')
@section('title', 'Application Details')
@section('content')
<a href="{{ route('landlord.applications.index') }}">Rental Applications</a>
<section class="property-panel mt-3">@include('landlord.partials.page-header',['heading'=>'Application Details','description'=>'Review the requested rental terms before making a decision.'])
@include('chat.entry', ['chatEntry' => $chatEntry, 'application' => $application])
@if(session('success'))<div class="alert alert-success" role="status">{{ session('success') }}</div>@endif
@if($errors->any())<div class="alert alert-danger" role="alert"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
@if($application->reservation_released_at)<p class="small text-secondary">Slot reservation released on {{ $application->reservation_released_at->format('d M Y H:i') }}.</p>@endif

<dl class="row">
<dt class="col-sm-4">Customer</dt><dd class="col-sm-8"><x-avatar :user="$application->tenantProfile->user" :size="32" class="me-2"/>{{ $application->tenantProfile->user->name }}</dd>
<dt class="col-sm-4">Property</dt><dd class="col-sm-8">{{ $application->property->title }}</dd>
<dt class="col-sm-4">Application monthly rental</dt><dd class="col-sm-8">RM {{ number_format((float)($application->pricing_snapshot['monthly_rent'] ?? $application->property->monthly_rent),2) }}@if(! $application->pricing_snapshot) (legacy: no submitted pricing snapshot)@endif</dd>
<dt class="col-sm-4">Move-in date</dt><dd class="col-sm-8">{{ $application->move_in_date->format('d M Y') }}</dd>
<dt class="col-sm-4">Duration</dt><dd class="col-sm-8">{{ $application->duration_months }} months</dd>
<dt class="col-sm-4">Occupants</dt><dd class="col-sm-8">{{ $application->requested_slots }}</dd>
<dt class="col-sm-4">Message</dt><dd class="col-sm-8 text-break">{{ $application->message ?: 'No message provided.' }}</dd>
<dt class="col-sm-4">Submitted</dt><dd class="col-sm-8">{{ ($application->submitted_at ?? $application->created_at)?->format('d M Y H:i') }}</dd>
<dt class="col-sm-4">Status</dt><dd class="col-sm-8">{{ ucfirst($application->status) }}</dd>
@if($application->reviewed_at)<dt class="col-sm-4">Reviewed</dt><dd class="col-sm-8">{{ $application->reviewed_at->format('d M Y H:i') }}</dd>@endif
@if($application->rejection_reason)<dt class="col-sm-4">Rejection reason</dt><dd class="col-sm-8 text-break">{{ $application->rejection_reason }}</dd>@endif
</dl>
<details class="mb-4"><summary>Application Pricing Breakdown</summary>@include('properties._pricing-breakdown', ['pricing' => $application->pricing_snapshot])</details><p class="small text-secondary">Approval reserves the requested slots under the existing capacity rules. It does not confirm payment or activate a tenancy.</p>
@if($application->status === 'pending')
<form method="POST" action="{{ route('landlord.applications.update',$application) }}" onsubmit="return confirm('Approve this rental application?')">@csrf @method('PATCH')<input type="hidden" name="decision" value="approve"><button class="btn btn-success">Approve Application</button></form>
<form class="mt-3" method="POST" action="{{ route('landlord.applications.update',$application) }}" onsubmit="return confirm('Reject this rental application?')">@csrf @method('PATCH')<input type="hidden" name="decision" value="reject"><label class="form-label" for="rejection_reason">Rejection reason (optional)</label><textarea class="form-control mb-2" id="rejection_reason" name="rejection_reason" maxlength="2000">{{ old('rejection_reason') }}</textarea><button class="btn btn-outline-danger">Reject Application</button></form>
@endif
@if($application->status === 'approved' && ! $application->rental)
<a class="btn btn-primary mt-3" href="{{ route('landlord.tenancies.create',$application) }}">Prepare Tenancy</a>
@endif
@if($application->rental)<a class="btn btn-outline-primary mt-3" href="{{ route('agreements.show',$application->rental) }}">View Tenancy Agreement</a>@endif
</section>
@endsection

