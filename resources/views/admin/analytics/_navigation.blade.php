<nav class="d-flex flex-wrap gap-2 mb-4" aria-label="Analytics and reports">
    @foreach (\App\Http\Controllers\Admin\AnalyticsController::PAGES as $key => $label)
        <?php $active = ($type ?? null) === $key; ?>
        <a class="btn btn-sm {{ $active ? 'btn-primary' : 'btn-outline-secondary' }}" href="{{ $key === 'marketplace' ? route('admin.analytics.index', $period->filters()) : route('admin.analytics.section', ['type'=>$key] + $period->filters()) }}" @if($active) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
    <a class="btn btn-sm {{ request()->routeIs('admin.reports.index') ? 'btn-primary' : 'btn-outline-secondary' }}" href="{{ route('admin.reports.index', $period->filters()) }}" @if(request()->routeIs('admin.reports.index')) aria-current="page" @endif>Reports</a>
</nav>
