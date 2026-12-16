@extends('layouts.admin')
@section('title','Analytics')
@section('content')
<x-admin.page-header title="Analytics" :subtitle="\App\Http\Controllers\Admin\AnalyticsController::PAGES[$type]"/>
@include('admin.analytics._navigation')
@include('admin.analytics._period', ['action'=>$type === 'marketplace' ? route('admin.analytics.index') : route('admin.analytics.section',$type)])
<?php
    $charts = [];
    $links = ['users'=>'admin.users.index','properties'=>'admin.properties.index','applications'=>'admin.applications.index','tenancies'=>'admin.tenancies.index','financial'=>'admin.payments.index'];
?>
@foreach ($sections as $section=>$groups)
    <section class="admin-card mb-4">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
            <h2 class="h5 mb-0">{{ \App\Services\AdminAnalyticsService::REPORTS[$section] }}</h2>
            <a href="{{ route($links[$section]) }}">View source records</a>
        </div>
        <p class="small text-secondary">{{ \App\Http\Controllers\Admin\AnalyticsController::NOTES[$section] }}</p>
        <div class="row g-3">
            @foreach ($groups as $group=>$metrics)
                <article class="col-12 col-xl-6">
                    <h3 class="h6">{{ $group }}</h3>
                    <?php
                        $isChart = str_contains(strtolower($group), 'trend') || str_contains(strtolower($group), 'registrations')
                            || in_array($group,['Current roles','Current property types','Liveability Score bands','Recorded decisions','Submission cohort progress to date','Current attempt statuses'],true);
                        $key = $section.'-'.count($charts);
                        if ($isChart && count($metrics) > 0) {
                            $charts[$key] = ['label'=>$group,'keys'=>array_keys($metrics),'values'=>array_values($metrics),
                                'line'=>str_contains(strtolower($group),'trend') || str_contains(strtolower($group),'registrations'),
                                'currency'=>str_contains($group,'MYR')];
                        }
                    ?>
                    @if($isChart && isset($charts[$key]))
                        <div style="height:235px" hidden><canvas data-analytics-chart="{{ $key }}" role="img" aria-label="{{ $group }} chart. Exact figures follow."></canvas></div>
                    @endif
                    @if (!$metrics)
                        <p class="text-secondary">No recorded data in this group.</p>
                    @else
                        <div class="table-responsive"><table class="table table-sm align-middle mb-0" aria-label="{{ $group }}">
                            <tbody>@foreach($metrics as $label=>$value)<tr><th scope="row" class="text-break">{{ $label === '' ? 'Unrecorded' : $label }}</th><td class="text-end">{{ $value ?? 'Unavailable' }}</td></tr>@endforeach</tbody>
                        </table></div>
                    @endif
                </article>
            @endforeach
        </div>
    </section>
@endforeach
@if($charts)
    <script id="admin-analytics-data" type="application/json">{!! \Illuminate\Support\Js::encode($charts) !!}</script>
    @push('scripts')<script type="module" src="{{ asset('build/admin-financial/admin-financial-charts.js') }}"></script>@endpush
@endif
@endsection
