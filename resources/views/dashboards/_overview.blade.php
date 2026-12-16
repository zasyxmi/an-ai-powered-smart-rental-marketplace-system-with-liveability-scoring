<div class="workspace row g-0">
    <aside class="col-lg-3 workspace-sidebar">
        <p class="eyebrow mb-3">{{ ucfirst(auth()->user()->role) }} workspace</p>
        <div class="fw-semibold mb-4">Your dashboard</div>
        <a class="btn btn-primary w-100 text-start" href="{{ route(auth()->user()->role.'.dashboard') }}" aria-current="page">Overview</a>
        @if (auth()->user()->role === 'landlord')
            <a class="btn btn-outline-secondary w-100 text-start mt-2" href="{{ route('landlord.properties.index') }}">My Properties</a>
        @endif
        <div class="border-top mt-4 pt-4 small-muted">Your account is active and ready.</div>
    </aside>
    <section class="col-lg-9 workspace-main">
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4">
            <div><p class="eyebrow mb-2">Account overview</p><h1 class="h2 mb-2">{{ $heading }}</h1><p class="text-secondary mb-0">Welcome back, {{ auth()->user()->name }}.</p></div>
            <span class="badge rounded-pill account-badge px-3 py-2">{{ ucfirst(auth()->user()->role) }}</span>
        </div>
        <div class="empty-state mb-4">
            <h2 class="h4 mb-2">{{ $workspaceTitle }}</h2>
            <p class="text-secondary mb-0">{{ $description }}</p>
        </div>
        <h2 class="h6 mb-3">Your account</h2>
        <dl class="row mb-0">
            <dt class="col-sm-4 text-secondary fw-normal">Full name</dt><dd class="col-sm-8">{{ auth()->user()->name }}</dd>
            <dt class="col-sm-4 text-secondary fw-normal">Email address</dt><dd class="col-sm-8 text-break">{{ auth()->user()->email }}</dd>
            <dt class="col-sm-4 text-secondary fw-normal">Account role</dt><dd class="col-sm-8">{{ ucfirst(auth()->user()->role) }}</dd>
            <dt class="col-sm-4 text-secondary fw-normal">Account status</dt><dd class="col-sm-8">Active</dd>
        </dl>
    </section>
</div>
