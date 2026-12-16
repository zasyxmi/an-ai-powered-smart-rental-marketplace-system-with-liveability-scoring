<nav class="tenant-nav mb-4" aria-label="Tenant navigation">
    @foreach([
        ['tenant.dashboard', 'Dashboard', 'dashboard', request()->routeIs('tenant.dashboard')],
        ['tenant.tenancies.index', 'My Tenancy & Bills', 'key', request()->routeIs('tenant.tenancies.*', 'tenant.bills.*', 'tenant.payments.*', 'tenant.terminations.*')],
        ['tenant.applications.index', 'My Applications', 'document', request()->routeIs('tenant.applications.*')],
        ['agreements.index', 'Agreements', 'document', request()->routeIs('agreements.*')],
        ['tenant.payment-history.index', 'Payment History', 'dashboard', request()->routeIs('tenant.payment-history.*')]
    ] as [$route, $label, $icon, $active])
        <a class="tenant-nav-link {{ $active ? 'is-active' : '' }}" href="{{ route($route) }}" @if($active) aria-current="page" @endif><x-admin.icon :name="$icon"/><span>{{ $label }}</span></a>
    @endforeach
    @include('partials.chat-navigation', ['linkClass' => 'tenant-nav-link'])
</nav>
