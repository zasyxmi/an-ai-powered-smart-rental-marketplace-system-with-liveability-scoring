@extends('layouts.admin')
<?php
    $title = ['transactions'=>'Payment Transactions','bills'=>'Rental Bills','reminders'=>'Payment Reminder Deliveries'][$kind];
    $route = 'admin.payments.'.$kind.'.index';
?>
@section('title',$title)
@section('content')
<x-admin.page-header :title="$title"/>
@include('admin.payments._navigation')
@if ($kind === 'transactions')<p class="text-secondary">Sandbox entries represent demo payments.</p>@endif
@if ($kind === 'reminders')<p class="text-secondary">Gmail API acceptance records the provider response. Inbox delivery is unconfirmed.</p>@endif
@if ($summary)
    <div class="row row-cols-2 row-cols-xl-4 g-3 mb-4">
        @foreach ($summary as $label=>$count)
            <div class="col"><div class="admin-card h-100"><div class="text-secondary">{{ $label }}</div><strong class="fs-4">{{ number_format($count) }}</strong></div></div>
        @endforeach
    </div>
@endif
<section class="admin-card mb-4">
    <form class="row g-3 align-items-end" method="GET" action="{{ route($route) }}">
        <div class="col-12 col-lg-4"><label for="q" class="form-label">Search records</label><input class="form-control" type="search" name="q" id="q" maxlength="100" value="{{ $filters['q'] ?? '' }}" placeholder="Reference, property or participant"></div>
        @foreach ($options + ['sort'=>$sorts,'per_page'=>[10=>10,25=>25,50=>50]] as $field=>$choices)
            <div class="col-6 col-lg-2">
                <label class="form-label" for="{{ $field }}">{{ ucfirst(str_replace('_',' ',$field)) }}</label>
                <select class="form-select" name="{{ $field }}" id="{{ $field }}">
                    @unless(in_array($field,['sort','per_page'],true))<option value="">All</option>@endunless
                    @foreach ($choices as $value=>$label)<option value="{{ $value }}" @selected((string)($filters[$field] ?? '') === (string)$value)>{{ $label }}</option>@endforeach
                </select>
            </div>
        @endforeach
        @foreach ($dates as $key=>$column)
            @foreach (['from','to'] as $edge)
                <?php $field = $key.'_'.$edge; ?>
                <div class="col-6 col-lg-3"><label class="form-label" for="{{ $field }}">{{ ucfirst(str_replace('_',' ',$key)) }} {{ $edge }}</label><input class="form-control" type="date" name="{{ $field }}" id="{{ $field }}" value="{{ $filters[$field] ?? '' }}"></div>
            @endforeach
        @endforeach
        @if ($kind === 'transactions')
            @foreach (['min_amount'=>'Minimum amount (RM)','max_amount'=>'Maximum amount (RM)'] as $key=>$label)
                <div class="col-6 col-lg-3"><label class="form-label" for="{{ $key }}">{{ $label }}</label><input class="form-control" type="number" min="0" step="0.01" name="{{ $key }}" id="{{ $key }}" value="{{ $filters[$key] ?? '' }}"></div>
            @endforeach
        @endif
        <div class="col-12"><details @if(isset($filters['tenant_id']) || isset($filters['landlord_id']) || isset($filters['property_id']) || isset($filters['tenancy_id'])) open @endif>
            <summary>Filter by linked record</summary><div class="row g-2 mt-1">
            @foreach (['tenant_id'=>'Tenant user ID','landlord_id'=>'Landlord user ID','property_id'=>'Property ID','tenancy_id'=>'Tenancy ID'] as $key=>$label)
                <div class="col-sm-4"><label class="form-label" for="{{ $key }}">{{ $label }}</label><input class="form-control" type="number" min="1" name="{{ $key }}" id="{{ $key }}" value="{{ $filters[$key] ?? '' }}"></div>
            @endforeach
            </div></details></div>
        <div class="col-12 d-flex flex-wrap gap-2"><button type="submit" class="btn btn-primary">Apply filters</button><a class="btn btn-outline-secondary" href="{{ route($route) }}">Reset filters</a></div>
        @if ($errors->any())<p class="text-danger" role="alert">{{ $errors->first() }}</p>@endif
    </form>
</section>
<section class="admin-card">
    <h2 id="payment-results" class="h5">Results</h2>
    @if ($records->isEmpty())
        <p class="mb-0">No records match these filters.</p>
    @else
        <p class="small text-secondary">{{ $records->firstItem() }}–{{ $records->lastItem() }} of {{ number_format($records->total()) }} matching records</p>
        <div class="table-responsive" role="region" aria-labelledby="payment-results" tabindex="0">
            <table class="table align-middle">
                <thead><tr>@foreach ($headings as $heading)<th scope="col">{{ $heading }}</th>@endforeach<th scope="col">Action</th></tr></thead>
                <tbody>@foreach($records as $row)<tr>
                    @foreach ($row['cells'] as $cell)
                        @if($loop->first)<th scope="row" class="text-break">{{ $cell }}</th>@else<td>{{ $cell }}</td>@endif
                    @endforeach
                    <td>@if($row['url'])<a class="btn btn-sm btn-outline-primary text-nowrap" href="{{ $row['url'] }}">{{ $kind === 'reminders' ? 'View Bill' : 'View Details' }}</a>@else—@endif</td>
                </tr>@endforeach</tbody>
            </table>
        </div>
    @endif
    {{ $records->links('pagination::bootstrap-5') }}
</section>
@endsection
