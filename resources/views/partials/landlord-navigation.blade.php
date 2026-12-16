<aside class="offcanvas-lg offcanvas-start landlord-sidebar" tabindex="-1" id="landlord-sidebar" aria-labelledby="landlord-menu-title">
    <div class="offcanvas-header"><h2 class="h5" id="landlord-menu-title">Landlord workspace</h2><button type="button" class="btn-close" data-bs-dismiss="offcanvas" data-bs-target="#landlord-sidebar" aria-label="Close workspace menu"></button></div>
    <div class="offcanvas-body d-flex flex-column">
        <nav aria-label="Landlord navigation" class="landlord-menu">
            <p class="eyebrow px-3">Workspace</p>
            @foreach([['landlord.dashboard','Overview','landlord.dashboard','dashboard'],['landlord.properties.index','My Properties','landlord.properties.*','home'],['landlord.applications.index','Rental Applications','landlord.applications.*','document'],['landlord.tenancies.index','Manage Tenancies','landlord.tenancies.*','key']] as [$route,$label,$pattern,$icon])
            @php($active = request()->routeIs($pattern) || ($route === 'landlord.tenancies.index' && request()->routeIs('agreements.*', 'landlord.terminations.*')))
            <a class="landlord-menu-link {{ $active ? 'is-active' : '' }} {{ $label === 'Rental Applications' && $workspaceUnseen > 0 ? 'has-new' : '' }}" href="{{ route($route) }}" @if($active) aria-current="page" @endif><x-admin.icon :name="$icon"/><span>{{ $label }}</span> @if($label === 'Rental Applications' && $workspaceUnseen > 0)<span class="badge text-bg-danger">NEW {{ $workspaceUnseen }}</span>@endif</a>
            @endforeach
            @include('partials.chat-navigation', ['linkClass' => 'landlord-menu-link'])
            <a class="landlord-menu-link {{ request()->routeIs('landlord.rent-collection.*') ? 'is-active' : '' }}" href="{{ route('landlord.rent-collection.index') }}" @if(request()->routeIs('landlord.rent-collection.*')) aria-current="page" @endif><x-admin.icon name="dashboard"/><span>Rent Collection</span></a>
            <a class="landlord-menu-link" href="#payment-reminder-bell" data-open-landlord-notifications>Notifications</a>
        </nav>
    </div>
</aside>


