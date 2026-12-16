@php($dates = ['today' => 'Today', '7d' => 'Last 7 days', '30d' => 'Last 30 days', 'month' => 'This month', 'all' => 'All recorded activity', 'custom' => 'Custom date range'])
<div class="col-12 col-sm-4 col-xl-3">
    <label for="period" class="form-label">Period (MYT)</label>
    <select id="period" name="period" class="form-select">
        @foreach ($dates as $key => $label)
            <option value="{{ $key }}" @selected($period->preset === $key)>{{ $label }}</option>
        @endforeach
        @if (! isset($dates[$period->preset]))
            <option value="{{ $period->preset }}" selected>{{ \App\Services\AnalyticsPeriod::PRESETS[$period->preset] }}</option>
        @endif
    </select>
</div>
@foreach (['from' => 'Custom start', 'to' => 'Custom end'] as $field => $label)
    <div class="col-6 col-sm-4 col-xl-3">
        <label for="{{ $field }}" class="form-label">{{ $label }}</label>
        <input id="{{ $field }}" type="date" name="{{ $field }}" class="form-control" value="{{ old($field, $period->filters()[$field] ?? '') }}">
    </div>
@endforeach
