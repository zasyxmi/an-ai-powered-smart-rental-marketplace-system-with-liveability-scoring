@extends('layouts.admin')
@section('title','Payments')
@push('styles')<link rel="stylesheet" href="{{ asset('css/admin-dashboard.css') }}">@endpush
@section('content')
<p><a href="{{ route('admin.terminations.index', ['status' => 'completed']) }}">Termination settlement records</a></p>
<div class="admin-dashboard">
    <x-admin.page-header title="Payments" subtitle="Monitor verified credits, rental balances and delivery records."/>
    @include('admin.payments._navigation')
    <section class="admin-card mb-4">
        <form method="GET" action="{{ route('admin.payments.index') }}" class="row g-3 align-items-end">
            <div class="col-sm-4">
                <label class="form-label" for="period">Reporting period (Malaysia)</label>
                <select name="period" id="period" class="form-select">
                    @foreach (\App\Http\Controllers\Admin\PaymentMonitoringController::PERIODS as $value=>$label)
                        <option value="{{ $value }}" @selected($period === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            @foreach (['from'=>'Custom start','to'=>'Custom end'] as $key=>$label)
                <div class="col-6 col-sm-3"><label for="{{ $key }}" class="form-label">{{ $label }}</label><input class="form-control" type="date" name="{{ $key }}" id="{{ $key }}" value="{{ $filters[$key] ?? '' }}"></div>
            @endforeach
            <div class="col-sm-2"><button class="btn btn-primary" type="submit">Apply</button></div>
            @if($errors->any())<p class="col-12 text-danger" role="alert">{{ $errors->first() }}</p>@endif
        </form>
    </section>
    @include('admin.partials.financial-overview')
    <section class="admin-card mt-4">
        <h2 class="h5">Requires attention</h2>
        <div class="d-flex flex-wrap gap-2">
            <a class="btn btn-outline-secondary" href="{{ route('admin.payments.bills.index',['balance_state'=>'overdue']) }}">Overdue bills · {{ $d['financialOverview']['obligations']['overdue'] }}</a>
            <a class="btn btn-outline-secondary" href="{{ route('admin.payments.bills.index',['balance_state'=>'review']) }}">Bills requiring review · {{ $d['financialOverview']['obligations']['inconsistent'] }}</a>
            <a class="btn btn-outline-secondary" href="{{ route('admin.payments.transactions.index',['status'=>'unresolved']) }}">Unresolved attempts · {{ $d['financialOverview']['unresolved'] }}</a>
            <a class="btn btn-outline-secondary" href="{{ route('admin.payments.transactions.index',['status'=>'failed']) }}">Failed attempts · {{ $d['financialOverview']['statuses']['failed'] ?? 0 }}</a>
            <a class="btn btn-outline-secondary" href="{{ route('admin.payments.transactions.index',['verification'=>'uncredited']) }}">Successful attempts requiring review · {{ $d['financialOverview']['uncredited_successful'] }}</a>
            <a class="btn btn-outline-secondary" href="{{ route('admin.payments.reminders.index',['status'=>'failed']) }}">Failed reminders · {{ ($d['financialOverview']['reminders']['gmail']['failed'] ?? 0) + ($d['financialOverview']['reminders']['in_app']['failed'] ?? 0) }}</a>
        </div>
    </section>
</div>
@endsection
