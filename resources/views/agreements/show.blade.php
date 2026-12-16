@extends('layouts.app')
@section('title','Digital Tenancy Agreement')
@section('content')
<div class="agreement-page">
    <div class="agreement-toolbar"><a class="btn btn-outline-secondary" href="{{ route(auth()->user()->role === 'landlord' ? 'landlord.tenancies.show' : 'tenant.tenancies.show', $rental) }}">{{ auth()->user()->role === 'landlord' ? 'Back to Manage Tenancy' : 'Back to My Tenancy' }}</a><button type="button" class="btn btn-outline-primary" data-print-agreement>Print Agreement</button></div>
    <header class="agreement-page-heading"><h1 class="h3">{{ auth()->user()->role === 'tenant' && $rental->status === 'awaiting_acceptance' ? 'Review Tenancy Agreement' : 'Recorded Tenancy Agreement' }}</h1><p class="text-secondary">Read the complete recorded terms below. This document is shared by the landlord and tenant.</p></header>
    @if(session('success'))<div class="alert alert-success" role="status">{{ session('success') }}</div>@endif
    @if($errors->any())<div class="alert alert-danger" role="alert"><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    @if($rental->status === 'awaiting_acceptance')<aside class="agreement-review-summary"><h2 class="h6">Key rental terms</h2><p class="mb-0">{{ $rental->agreement_snapshot['property']['title'] ?? 'Property not recorded' }} · MYR {{ $rental->agreement_snapshot['terms']['monthly_rent'] ?? 'Not recorded' }} / month · {{ $rental->agreement_snapshot['terms']['duration_months'] ?? 'Not recorded' }} months · {{ $rental->agreement_snapshot['occupants'] ?? 'Not recorded' }} occupant(s)</p></aside>@endif
    @include('agreements._document', ['rental'=>$rental])
@if(auth()->user()->role === 'tenant' && $rental->status === 'awaiting_acceptance')
    <section class="agreement-actions" aria-label="Agreement decision">
<form method="POST" action="{{ route('agreements.update',$rental) }}" onsubmit="return confirm('Accept this exact agreement and activate the tenancy?')">@csrf @method('PATCH')<input type="hidden" name="decision" value="accept"><input type="hidden" name="agreement_hash" value="{{ $rental->agreement_hash }}"><input type="hidden" name="agreement_version" value="{{ $rental->agreement_version }}"><div class="form-check mb-3"><input class="form-check-input" type="checkbox" id="acknowledged" name="acknowledged" value="1" required><label class="form-check-label" for="acknowledged">I have read and understood this agreement and agree to its rental terms.</label></div><button class="btn btn-primary">Accept Agreement</button></form>
<form class="mt-3" method="POST" action="{{ route('agreements.update',$rental) }}" onsubmit="return confirm('Decline this agreement?')">@csrf @method('PATCH')<input type="hidden" name="decision" value="decline"><input type="hidden" name="agreement_hash" value="{{ $rental->agreement_hash }}"><input type="hidden" name="agreement_version" value="{{ $rental->agreement_version }}"><label class="form-label" for="reason">Decline reason (optional)</label><textarea class="form-control mb-2" name="reason" id="reason" maxlength="2000">{{ old('reason') }}</textarea><button class="btn btn-outline-danger">Decline Agreement</button></form>
</section>
@endif
</div>
@endsection



