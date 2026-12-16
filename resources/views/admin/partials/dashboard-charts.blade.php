@php($registration = $d['charts']['registrations'])
<div class="dashboard-activity-grid">
    <article class="admin-card dashboard-trend" aria-labelledby="registration-trend">
        <header class="dashboard-card-heading"><h3 id="registration-trend">User Registration Trend</h3><p>{{ $d['newUsers'] }} new registrations · {{ \App\Services\AdminDashboardService::RANGES[$d['range']] }} · {{ ucfirst($registration['interval']) }}</p></header>
        @if($d['newUsers'] === 0)<p class="dashboard-chart-empty">No user registrations during this period.</p>@else
        <div class="dashboard-chart-scroll" tabindex="0" role="region" aria-label="Registration counts by period">
            <table class="table dashboard-registration-table"><caption>New marketplace registrations by Malaysia calendar {{ $registration['interval'] === 'daily' ? 'day' : 'month' }}</caption><thead><tr><th scope="col">Period</th><th scope="col">Tenants</th><th scope="col">Landlords</th></tr></thead><tbody>
            @foreach($registration['labels'] as $index => $label)<tr><th scope="row"><time datetime="{{ $registration['keys'][$index] }}">{{ $label }}</time></th>@foreach($registration['datasets'] as $series)<td>{{ $series['data'][$index] }}</td>@endforeach</tr>@endforeach
            </tbody></table>
        </div>@endif
    </article>
    <div class="dashboard-chart-stack">
        <article class="admin-card" aria-labelledby="user-distribution"><header class="dashboard-card-heading"><h3 id="user-distribution">User Distribution</h3><p>Current marketplace users</p></header>
            @include('admin.partials.chart-breakdown', ['chart' => $d['charts']['users'], 'empty' => 'No marketplace users yet.', 'percentages' => true])
        </article>
        <article class="admin-card" aria-labelledby="application-overview"><header class="dashboard-card-heading"><h3 id="application-overview">Rental Application Overview</h3><p>Current status snapshot · {{ array_sum($d['applications']) }} applications</p></header>
            @include('admin.partials.chart-breakdown', ['chart' => $d['charts']['applications'], 'empty' => 'No rental applications yet.', 'percentages' => false])
            <dl class="admin-facts"><dt>Awaiting agreement acceptance</dt><dd>{{ $d['agreements']['awaiting'] }}</dd><dt>Declined agreements</dt><dd>{{ $d['agreements']['declined'] }}</dd></dl>
        </article>
    </div>
</div>
<script type="application/json" id="admin-chart-data">{!! \Illuminate\Support\Js::encode($d['charts']) !!}</script>
