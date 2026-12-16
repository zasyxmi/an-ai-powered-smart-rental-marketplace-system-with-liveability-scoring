@extends('layouts.admin')
@section('title','Reports')
@section('content')
<x-admin.page-header title="Reports" subtitle="Download marketplace analytics for the selected period."/>
@include('admin.analytics._navigation')
@include('admin.analytics._period', ['action'=>route('admin.reports.index')])
<div class="row g-3">
    @foreach (\App\Services\AdminAnalyticsService::REPORTS as $type=>$title)
        <section class="col-md-6 col-xl-4"><div class="admin-card h-100 d-flex flex-column">
            <h2 class="h5">{{ $title }}</h2>
            <p class="text-secondary small">{{ $type === 'marketplace' ? 'Summary metrics across users, properties, rentals and finance.' : \App\Http\Controllers\Admin\AnalyticsController::NOTES[$type] }}</p>
            <div class="d-flex gap-2 mt-auto">
                @foreach (['csv','pdf'] as $format)
                    <form method="POST" action="{{ route('admin.reports.export', [$type,$format]) }}">
                        @csrf
                        @foreach($period->filters() as $name=>$value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
                        <button type="submit" class="btn btn-sm btn-outline-primary" aria-label="Download {{ strtoupper($format) }} for {{ $title }}">{{ strtoupper($format) }}</button>
                    </form>
                @endforeach
            </div>
        </div></section>
    @endforeach
</div>
@endsection
