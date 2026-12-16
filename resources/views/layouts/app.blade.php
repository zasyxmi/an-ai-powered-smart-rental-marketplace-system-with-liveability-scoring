@php
    $actor = auth()->user();
    $isLandlordWorkspace = $actor?->role === 'landlord' && $actor->hasVerifiedEmail() && request()->routeIs('landlord.*', 'agreements.*');
    $isTenantPortal = $actor?->role === 'tenant' && $actor->hasVerifiedEmail() && request()->routeIs('tenant.*', 'agreements.*');
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Welcome') · SmartRental</title>
    <link rel="stylesheet" href="{{ asset('vendor/bootstrap/bootstrap.min.css') }}">
    <link rel="stylesheet" href="{{ asset('css/smart-rental.css') }}">
    @stack('styles')
    @if($isLandlordWorkspace || $isTenantPortal)
        <link rel="stylesheet" href="{{ asset('css/rental-portal.css') }}">
    @endif
</head>
<body @class(['rental-portal' => $isLandlordWorkspace || $isTenantPortal, 'landlord-workspace' => $isLandlordWorkspace, 'tenant-workspace' => $isTenantPortal])>
<a class="visually-hidden-focusable position-absolute bg-white p-3" href="#main-content">Skip to content</a>
<header class="portal-topbar bg-white border-bottom">
    <nav class="navbar">
        <div class="container page-shell d-flex gap-3 justify-content-between">
            <a class="brand d-flex align-items-center" href="{{ route('home') }}"><span class="brand-mark" aria-hidden="true">⌂</span>SmartRental</a>
            <div class="portal-header-actions d-flex flex-wrap align-items-center gap-2">
                @if(auth()->check() && in_array(auth()->user()->role, ['tenant','landlord'], true) && auth()->user()->account_status === 'active' && auth()->user()->hasVerifiedEmail() && ! $isLandlordWorkspace && ! (request()->routeIs('tenant.*', 'agreements.*')))
                    @include('partials.chat-navigation')
                @endif
                <a class="btn btn-sm btn-outline-secondary portal-browse" href="{{ route('properties.index') }}">Browse Properties</a>
                @auth
                    @if(in_array(auth()->user()->role, ['tenant', 'landlord'], true) && auth()->user()->account_status === 'active' && auth()->user()->hasVerifiedEmail())
                        @include('partials.payment-reminder-bell')
                    @endif
                    @if (auth()->user()->role === 'landlord' && auth()->user()->hasVerifiedEmail() && ! $isLandlordWorkspace)
                        <a class="btn btn-sm btn-outline-secondary" href="{{ route('landlord.properties.index') }}">My Properties</a>
                    @endif
                    @unless($isTenantPortal || $isLandlordWorkspace)<a class="btn btn-sm btn-outline-secondary" href="{{ route('dashboard') }}">Dashboard</a>@endunless
                    @if(in_array(auth()->user()->role, ['tenant', 'landlord'], true))
                        @include('partials.account-menu')
                    @else<form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <button class="btn btn-sm btn-primary" type="submit">Log out</button>
                    </form>@endif
                @else
                    <a class="btn btn-sm btn-outline-secondary" href="{{ route('login') }}">Log in</a>
                    <a class="btn btn-sm btn-primary" href="{{ route('register') }}">Register</a>
                @endauth
            </div>
        </div>
    </nav>
</header>
<main id="main-content" class="portal-main container page-shell py-4 py-md-5">
    @if($isLandlordWorkspace)
        <button class="btn btn-outline-primary d-lg-none mb-3" type="button" data-bs-toggle="offcanvas" data-bs-target="#landlord-sidebar" aria-controls="landlord-sidebar">Workspace menu</button>
        <div class="landlord-shell">
        @include('partials.landlord-navigation')
        <div class="landlord-main">
        <nav aria-label="Breadcrumb" class="small mb-3"><a href="{{ route('landlord.dashboard') }}">Workspace</a><span aria-hidden="true"> / </span><span>@yield('title')</span></nav>
    @endif
    @if($isTenantPortal)
        @include('partials.tenant-navigation')
    @endif
    @if (session('status'))
        <div class="alert alert-success" role="status">{{ session('status') }}</div>
    @endif
    @yield('content')
    @if($isLandlordWorkspace)</div></div>@endif
</main>
<footer class="container page-shell pb-4 footer d-flex flex-wrap gap-2 justify-content-between">
    <span>Smart Rental Marketplace System with Liveability Score</span>
    @guest
        <a href="{{ route('admin.login') }}">Admin sign in</a>
    @else
        <span>Signed in as {{ auth()->user()->name }}</span>
    @endguest
</footer>
<script src="{{ asset('vendor/bootstrap/bootstrap.bundle.min.js') }}" defer></script>
@if($isLandlordWorkspace)<script src="{{ asset('js/landlord-workspace.js') }}" defer></script>@endif
@yield('scripts')
@stack('scripts')
@if(auth()->check() && in_array(auth()->user()->role, ['tenant','landlord'], true) && auth()->user()->account_status === 'active' && auth()->user()->hasVerifiedEmail() && ! request()->routeIs('tenant.conversations.show', 'landlord.conversations.show'))
    @if(app(\Illuminate\Foundation\Vite::class)->isRunningHot() || is_file(public_path('build/manifest.json')))
        @vite('resources/js/app.js')
    @endif
@endif
</body>
</html>


