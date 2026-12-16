@php($finance = $d['financialOverview'])
<section class="dashboard-section admin-card dashboard-financial" aria-labelledby="financial-overview">
    <div class="dashboard-section-heading"><h2 id="financial-overview">@isset($periodLabel)Financial Overview @else<a href="{{ route('admin.payments.index') }}">Financial Overview</a>@endisset</h2><span>{{ $periodLabel ?? \App\Services\AdminDashboardService::RANGES[$d['range']] }}</span></div>
    <p class="dashboard-disclosure">Demo transactions · Sandbox values are not actual funds received or landlord bank settlements.</p>
    <div class="dashboard-financial-grid">
        <div><h3>Verified Payment Volume</h3><strong>RM {{ $d['money']->money($d['financial']['gross']) }}</strong></div>
        <div><h3>Recorded Platform Fees</h3><strong>{{ $d['financial']['missing_allocations'] ? 'Unavailable' : 'RM '.$d['money']->money($d['financial']['fees']) }}</strong></div>
        <div><h3>Expected Landlord Allocation</h3><strong>{{ $d['financial']['missing_allocations'] ? 'Unavailable' : 'RM '.$d['money']->money($d['financial']['allocation']) }}</strong></div>
        <div><h3>Current Outstanding Rent</h3><strong>{{ $finance['obligations']['inconsistent'] ? 'Unavailable' : 'RM '.$d['outstanding'] }}</strong><small>Due today or overdue</small></div>
        @isset($periodLabel)
            <div><h3>Current Overdue Balance</h3><strong>{{ $finance['obligations']['inconsistent'] ? 'Unavailable' : 'RM '.$d['money']->money($finance['obligations']['overdue_amount']) }}</strong></div>
            <div><h3>Verified Transactions</h3><strong>{{ $d['financial']['count'] }}</strong><small>Selected period</small></div>
        @endisset
    </div>
    <p class="dashboard-financial-note">{{ $d['financial']['count'] }} verified transactions in period · Future rental commitments: {{ $finance['obligations']['inconsistent'] ? 'Unavailable' : 'RM '.$d['money']->money($finance['obligations']['upcoming']) }}.</p>
    @if($d['financial']['missing_allocations'])<p class="small text-warning" role="status">{{ $d['financial']['missing_allocations'] }} verified payment allocation record(s) unavailable or inconsistent.</p>@endif
    @if($finance['unsupported_environment_count'])<p class="small text-warning" role="status">{{ $finance['unsupported_environment_count'] }} payment attempt(s) have an unsupported or unknown environment. They are excluded from Sandbox financial totals; live totals are unavailable.</p>@endif
    @if($finance['obligations']['inconsistent'])<p class="small text-warning" role="status">{{ $finance['obligations']['inconsistent'] }} bill record(s) require review. Complete bill balance totals are unavailable.</p>@endif
    <div class="dashboard-support-grid dashboard-section" data-admin-financial-charts>
        <article aria-labelledby="payment-volume-chart"><header class="dashboard-card-heading"><h3 id="payment-volume-chart">Verified Payment Volume</h3><p>Sandbox · {{ $periodLabel ?? \App\Services\AdminDashboardService::RANGES[$d['range']] }}</p></header>
            @if($d['financial']['count'])<div class="dashboard-financial-chart" hidden><canvas data-financial-chart="payments" role="img" aria-label="Verified Sandbox payment volume in Malaysian Ringgit. Exact values are in Financial activity details below."></canvas></div>@else<p class="dashboard-chart-empty">No verified rental payments during this period.</p>@endif
        </article>
        <article aria-labelledby="service-fee-chart"><header class="dashboard-card-heading"><h3 id="service-fee-chart">Recorded Service Fees</h3><p>Recorded allocations · Not realized revenue</p></header>
            @if($d['financial']['count'] > $d['financial']['missing_allocations'])<div class="dashboard-financial-chart" hidden><canvas data-financial-chart="fees" role="img" aria-label="Recorded Sandbox service fees in Malaysian Ringgit. Exact values are in Financial activity details below."></canvas></div>@else<p class="dashboard-chart-empty">{{ $d['financial']['missing_allocations'] ? 'Recorded service fees unavailable.' : 'No service fees recorded during this period.' }}</p>@endif
        </article>
    </div>
    <details class="dashboard-financial-history"><summary>Financial activity details</summary>
        <div class="dashboard-chart-scroll" role="region" tabindex="0" aria-label="Exact financial chart values"><table class="table dashboard-registration-table"><caption>Sandbox financial values by {{ count($finance['chart']['keys']) && strlen($finance['chart']['keys'][0]) === 10 ? 'day' : 'month' }} · MYR</caption><thead><tr><th scope="col">Period</th><th scope="col">Payments (RM)</th><th scope="col">Fees (RM)</th></tr></thead><tbody>
        @foreach($finance['chart']['labels'] as $index => $label)<tr><th scope="row"><time datetime="{{ $finance['chart']['keys'][$index] }}">{{ $label }}</time></th><td>{{ $d['money']->money($finance['chart']['payments'][$index]) }}</td><td>{{ $finance['chart']['fees'][$index] === null ? 'Unavailable' : $d['money']->money($finance['chart']['fees'][$index]) }}</td></tr>@endforeach
        </tbody></table></div>
    </details>
    <details class="dashboard-financial-history"><summary>Payment Attempts &amp; Reminder Records</summary>
        <p class="small text-secondary">Current ledger snapshot · Attempts are not rental bills.</p>
        <dl class="admin-facts"><dt>Verified rental credits</dt><dd>{{ $finance['verified_current'] }}</dd><dt>Successful attempts requiring credit review</dt><dd>{{ $finance['uncredited_successful'] }}</dd>@foreach($finance['statuses'] as $status => $count)<dt>{{ \App\Services\Payments\PaymentHistoryService::LABELS[$status] ?? ucfirst($status) }}</dt><dd>{{ $count }}</dd>@endforeach</dl>
        <p class="small text-secondary mt-3">Gmail API acceptance does not confirm inbox delivery.</p>
        <dl class="admin-facts"><dt>Gmail API accepted</dt><dd>{{ $finance['acknowledged']['gmail'] }}</dd><dt>In-app notifications committed</dt><dd>{{ $finance['acknowledged']['in_app'] }}</dd>
        @foreach($finance['reminders'] as $channel => $statuses)@foreach($statuses as $status => $count)@if(!in_array($status, ['gmail_accepted', 'in_app_committed'], true))<dt>{{ $channel === 'gmail' ? 'Gmail' : 'In-app' }} · {{ ucfirst(str_replace('_', ' ', $status)) }}</dt><dd>{{ $count }}</dd>@endif @endforeach @endforeach</dl>
    </details>
</section>
<script type="application/json" id="admin-financial-data">{!! \Illuminate\Support\Js::encode($finance['chart']) !!}</script>
@push('scripts')<script type="module" src="{{ asset('build/admin-financial/admin-financial-charts.js') }}"></script>@endpush
