<section class="admin-card" aria-labelledby="requires-attention">
    <header class="dashboard-card-heading">
        <h2 id="requires-attention">Requires Attention</h2>
        <p>Current obligations and pending attempts</p>
    </header>
    <ul class="dashboard-attention list-unstyled mb-0">
        <li>
            <span><a href="{{ route('admin.payments.bills.index', ['balance_state' => 'overdue']) }}">Overdue rental bills</a><br><small>Remaining: {{ $d['financialOverview']['obligations']['inconsistent'] ? 'Unavailable' : 'RM '.$d['money']->money($d['financialOverview']['obligations']['overdue_amount']) }}</small></span>
            <strong class="{{ $d['overdue'] ? 'dashboard-count--critical' : '' }}">{{ $d['financialOverview']['obligations']['inconsistent'] ? 'Unavailable' : $d['overdue'] }}</strong>
        </li>
        <li>
            <a href="{{ route('admin.payments.transactions.index', ['status' => 'unresolved']) }}">Unresolved payment attempts</a>
            <strong class="{{ $d['pending'] ? 'dashboard-count--pending' : '' }}">{{ $d['pending'] }}</strong>
        </li>
        <li><a href="{{ route('admin.applications.index', ['stage' => 'pending']) }}">Applications awaiting landlord decisions</a><strong>{{ $d['applications']['pending'] ?? 0 }}</strong></li>
    </ul>
    <div class="dashboard-attempt-history">
        <h3>Recorded failures</h3>
        <dl class="admin-facts">
            <dt>Payment attempts updated in selected period</dt><dd>{{ $d['financialOverview']['historical_failures'] }}</dd>
            <dt>Email reminder failures across all dates</dt><dd>{{ $d['financialOverview']['reminders']['gmail']['failed'] ?? 0 }}</dd>
        </dl>
        <p class="dashboard-financial-note">Historical failures do not mean a bill is still unpaid.</p>
    </div>
</section>
