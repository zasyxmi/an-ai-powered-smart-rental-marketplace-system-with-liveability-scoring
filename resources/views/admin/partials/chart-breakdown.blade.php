@php($chartTotal = array_sum($chart['values']))
@if($chartTotal === 0)
    <p class="dashboard-chart-empty">{{ $empty }}</p>
@else
    <ul class="dashboard-chart-breakdown list-unstyled mb-0">
        @foreach($chart['labels'] as $index => $label)
            <li><div class="dashboard-chart-label"><span>{{ $label }}</span><strong>{{ $chart['values'][$index] }}@if($percentages)<small> · {{ number_format(100 * $chart['values'][$index] / $chartTotal, 1) }}%</small>@endif</strong></div>
                <div class="dashboard-chart-track" aria-hidden="true"><span style="width:{{ 100 * $chart['values'][$index] / $chartTotal }}%;background-color:{{ $chart['colors'][$index] }}"></span></div>
            </li>
        @endforeach
    </ul>
@endif
