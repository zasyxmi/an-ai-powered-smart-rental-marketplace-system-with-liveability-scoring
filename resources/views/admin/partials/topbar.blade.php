<header class="admin-topbar">
    <button type="button" class="admin-toggle d-lg-none" data-bs-toggle="offcanvas" data-bs-target="#admin-sidebar" aria-controls="admin-sidebar" aria-label="Open navigation"><x-admin.icon name="menu"/></button>
    <button type="button" class="admin-toggle d-none d-lg-inline-flex" data-admin-collapse aria-controls="admin-sidebar" aria-expanded="true" aria-label="Collapse sidebar" title="Collapse sidebar"><x-admin.icon name="menu"/></button>
    <nav aria-label="Breadcrumb" class="admin-breadcrumb">@hasSection('breadcrumbs')@yield('breadcrumbs')@else<span>Admin Portal</span><span aria-hidden="true">/</span><span aria-current="page">@yield('title')</span>@endif</nav>
    <div class="dropdown ms-auto"><button class="admin-account-toggle dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="My Account"><x-avatar :user="auth()->user()" :size="36"/><span class="admin-account-info"><strong class="admin-name">{{ auth()->user()->name }}</strong><small>{{ ucfirst(auth()->user()->role) }}</small></span></button>
        <ul class="dropdown-menu dropdown-menu-end"><li><form method="POST" action="{{ route('logout') }}">@csrf<button type="submit" class="dropdown-item">Log out</button></form></li></ul>
    </div>
</header>
