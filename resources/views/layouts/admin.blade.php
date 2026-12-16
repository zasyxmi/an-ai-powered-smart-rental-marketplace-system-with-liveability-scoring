<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title') · SmartRental Admin</title>
    <link rel="stylesheet" href="{{ asset('vendor/bootstrap/bootstrap.min.css') }}"><link rel="stylesheet" href="{{ asset('css/smart-rental.css') }}"><link rel="stylesheet" href="{{ asset('css/admin-workspace.css') }}">
    @stack('styles')
</head>
<body class="admin-workspace">
<a class="visually-hidden-focusable admin-skip" href="#admin-main">Skip to content</a>
<div class="admin-shell">
    @include('admin.partials.sidebar')
    <div class="admin-main">
        @include('admin.partials.topbar')
        <main id="admin-main" class="admin-content" tabindex="-1">
            @if(session('status'))<p class="alert alert-success" role="status">{{ session('status') }}</p>@endif
            @if($errors->any())<div class="alert alert-danger" role="alert">@foreach($errors->all() as $error)<p class="mb-0">{{ $error }}</p>@endforeach</div>@endif
            @yield('page-header')
            @yield('content')
        </main>
        <footer class="admin-footer">SmartRental <span>Admin Portal</span></footer>
    </div>
</div>
<script src="{{ asset('vendor/bootstrap/bootstrap.bundle.min.js') }}" defer></script>
<script src="{{ asset('js/admin-workspace.js') }}" defer></script>
@stack('scripts')
</body>
</html>
