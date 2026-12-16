@extends('layouts.app')
@section('title', $admin ? 'Admin sign in' : 'Log in')
@section('content')
<div class="auth-panel row g-0 mx-auto">
    <aside class="col-md-5">
        <div class="auth-aside">
            <div><p class="eyebrow">{{ $admin ? 'Administrator access' : 'Welcome back' }}</p><h2 class="mb-3">{{ $admin ? 'Keep the community in good hands.' : 'Pick up where you left off.' }}</h2><p>{{ $admin ? 'Sign in with your administrator account to access the admin workspace.' : 'Your rental journey has a home here. Sign in to your tenant or landlord account.' }}</p></div>
            <div class="aside-details feature-line">{{ $admin ? 'Reserved for authorised administrators.' : 'One account. Your own rental workspace.' }}</div>
        </div>
    </aside>
    <div class="col-md-7 auth-body">
        <p class="eyebrow">{{ $admin ? 'SmartRental administration' : 'Your account' }}</p>
        <h1 class="h2 mb-2">{{ $admin ? 'Admin sign in' : 'Log in to SmartRental' }}</h1>
        <p class="text-secondary mb-4">{{ $admin ? 'Tenant and landlord accounts cannot sign in here.' : 'Enter your email address and password.' }}</p>
        <form method="POST" action="{{ route($admin ? 'admin.login.store' : 'login.store') }}">
            @csrf
            <div class="mb-3">
                <label class="form-label" for="email">Email address</label>
                <input class="form-control @error('email') is-invalid @enderror" id="email" type="email" name="email" value="{{ old('email') }}" autocomplete="username" maxlength="255" required autofocus @error('email') aria-invalid="true" aria-describedby="email-error" @enderror>
                @error('email')<div class="invalid-feedback" id="email-error" role="alert">{{ $message }}</div>@enderror
            </div>
            <div class="mb-3">
                <label class="form-label" for="password">Password</label>
                <input class="form-control @error('password') is-invalid @enderror" id="password" type="password" name="password" autocomplete="current-password" required @error('password') aria-invalid="true" aria-describedby="password-error" @enderror>
                @error('password')<div class="invalid-feedback" id="password-error">{{ $message }}</div>@enderror
            </div>
            <div class="form-check mb-4"><input class="form-check-input" type="checkbox" id="remember" name="remember" value="1" @checked(old('remember'))><label class="form-check-label small" for="remember">Remember me on this device</label></div>
            @error('remember')<p class="text-danger small">{{ $message }}</p>@enderror
            @unless ($admin)
                <div class="small mb-3">
                    <a href="{{ route('password.request') }}">Forgot Password?</a>
                </div>
            @endunless
            <button class="btn btn-primary w-100" type="submit">{{ $admin ? 'Sign in as administrator' : 'Log in' }}</button>
        </form>
        <div class="border-top mt-4 pt-3 small-muted">
            @if ($admin)
                Tenant or landlord? <a href="{{ route('login') }}">Use the regular login</a>.
            @else
                New to SmartRental? <a href="{{ route('register') }}">Create an account</a>.
            @endif
        </div>
    </div>
</div>
@endsection
