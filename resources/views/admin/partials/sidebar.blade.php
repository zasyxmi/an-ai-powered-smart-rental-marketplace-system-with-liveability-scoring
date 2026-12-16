<aside class="offcanvas-lg offcanvas-start admin-sidebar" id="admin-sidebar" tabindex="-1" aria-label="Administrator workspace">
    <div class="offcanvas-header"><span class="fw-semibold">Admin Portal</span><button type="button" class="btn-close btn-close-white" data-bs-dismiss="offcanvas" data-bs-target="#admin-sidebar" aria-label="Close navigation"></button></div>
    <div class="offcanvas-body">
        <a class="admin-brand" href="{{ route('admin.dashboard') }}" aria-label="SmartRental Admin Portal dashboard" title="SmartRental Admin Portal"><span class="admin-brand-icon"><x-admin.icon name="home"/></span><span class="admin-nav-text">SmartRental<small>Admin Portal</small></span></a>
        <nav class="admin-navigation" aria-label="Admin navigation">
            {{-- Activate future sections only when their authorized routes exist; no placeholder links. --}}
            @foreach(['Overview'=>[['Dashboard','admin.dashboard','admin.dashboard','dashboard']], 'Management'=>[['User Management','admin.users.index','admin.users.*','users'],['Properties','admin.properties.index','admin.properties.*','home'],['Rental Applications','admin.applications.index','admin.applications.*','document'],['Tenancies','admin.tenancies.index','admin.tenancies.*','key'],['Tenancy Terminations','admin.terminations.index','admin.terminations.*','document'],['Payments','admin.payments.index','admin.payments.*','dashboard']], 'Insights'=>[['Analytics and Reports','admin.analytics.index','admin.analytics.*,admin.reports.*','dashboard'],['AI and API Monitoring','admin.api-monitoring.index','admin.api-monitoring.*','dashboard'],['Audit Logs',null,null,null]]] as $group=>$items)
                @php($availableItems = array_filter($items, fn ($item) => $item[1] && \Illuminate\Support\Facades\Route::has($item[1])))
                @if($availableItems)<p class="admin-nav-label">{{ $group }}</p>@endif
                @foreach($items as [$label,$route,$pattern,$icon])
                    @if($route && \Illuminate\Support\Facades\Route::has($route))
                        <a class="admin-nav-link {{ request()->routeIs(...explode(',',$pattern)) ? 'is-active' : '' }}" href="{{ route($route) }}" aria-label="{{ $label }}" title="{{ $label }}" @if(request()->routeIs(...explode(',',$pattern))) aria-current="page" @endif><x-admin.icon :name="$icon"/><span class="admin-nav-text">{{ $label }}</span></a>
                    @endif
                @endforeach
            @endforeach
        </nav>
        <div class="admin-sidebar-account"><p class="admin-nav-label">Account</p><form method="POST" action="{{ route('logout') }}">@csrf<button type="submit" class="admin-nav-link" aria-label="Log out" title="Log out"><x-admin.icon name="logout"/><span class="admin-nav-text">Log out</span></button></form></div>
    </div>
</aside>
