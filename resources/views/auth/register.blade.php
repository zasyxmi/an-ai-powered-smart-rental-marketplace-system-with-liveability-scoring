@extends('layouts.app')
@section('title', 'Create an account')
@section('content')
<div class="auth-panel row g-0">
    <aside class="col-lg-5">
        <div class="auth-aside">
            <div><p class="eyebrow">Start your rental journey</p><h2 class="mb-3">A place to live.<br>A space to belong.</h2><p class="mb-0">Join as a tenant looking for your next home, or a landlord welcoming someone into theirs.</p></div>
            <div class="aside-details mt-5">
                <div class="feature-line"><span class="step-number">01</span><div class="mt-1">Create your account</div></div>
                <div class="feature-line"><span class="step-number">02</span><div class="mt-1">Verify your email</div></div>
                <div class="feature-line"><span class="step-number">03</span><div class="mt-1">Access your rental workspace</div></div>
            </div>
        </div>
    </aside>
    <div class="col-lg-7 auth-body">
        <p class="eyebrow">Welcome to SmartRental</p>
        <h1 class="h2 mb-2">Create your account</h1>
        <p class="text-secondary mb-4">Already registered? <a href="{{ route('login') }}">Log in</a></p>
        @if ($errors->any())
            <div class="alert alert-danger py-2" role="alert">Please check the highlighted fields below.</div>
        @endif
        <form method="POST" action="{{ route('register.store') }}">
            @csrf
            <div class="mb-3">
                <label class="form-label" for="name">Full name</label>
                <input class="form-control @error('name') is-invalid @enderror" id="name" name="name" value="{{ old('name') }}" autocomplete="name" maxlength="255" required autofocus @error('name') aria-describedby="name-error" aria-invalid="true" @enderror>
                @error('name')<div class="invalid-feedback" id="name-error">{{ $message }}</div>@enderror
            </div>
            <div class="row g-3 mb-3">
                <div class="col-md-6">
                    <label class="form-label" for="email">Email address</label>
                    <input class="form-control @error('email') is-invalid @enderror" id="email" type="email" name="email" value="{{ old('email') }}" autocomplete="email" maxlength="255" required @error('email') aria-describedby="email-error" aria-invalid="true" @enderror>
                    @error('email')<div class="invalid-feedback" id="email-error">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="phone">Phone number</label>
                    <input class="form-control @error('phone') is-invalid @enderror" id="phone" type="tel" name="phone" value="{{ old('phone') }}" autocomplete="tel" placeholder="+60123456789" maxlength="20" required @error('phone') aria-describedby="phone-error" aria-invalid="true" @enderror>
                    @error('phone')<div class="invalid-feedback" id="phone-error">{{ $message }}</div>@enderror
                </div>
            </div>
            <fieldset class="mb-3">
                <legend class="form-label">I am registering as</legend>
                <div class="row g-2">
                    <div class="col-6"><label class="role-option"><input type="radio" name="role" value="tenant" @checked(old('role', 'tenant') === 'tenant') required> <strong class="ms-1">Tenant</strong><span class="d-block small-muted mt-1">Looking for a home</span></label></div>
                    <div class="col-6"><label class="role-option"><input type="radio" name="role" value="landlord" @checked(old('role') === 'landlord')> <strong class="ms-1">Landlord</strong><span class="d-block small-muted mt-1">Offering a rental</span></label></div>
                </div>
                @error('role')<div class="text-danger small mt-1" role="alert">{{ $message }}</div>@enderror
            </fieldset>
            <div class="row g-3 mb-2">
                <div class="col-md-6"><label class="form-label" for="password">Password</label><input class="form-control @error('password') is-invalid @enderror" id="password" type="password" name="password" autocomplete="new-password" minlength="8" maxlength="72" required aria-describedby="password-help @error('password') password-error @enderror" @error('password') aria-invalid="true" @enderror>@error('password')<div class="invalid-feedback" id="password-error">{{ $message }}</div>@enderror</div>
                <div class="col-md-6"><label class="form-label" for="password_confirmation">Confirm password</label><input class="form-control" id="password_confirmation" type="password" name="password_confirmation" autocomplete="new-password" minlength="8" maxlength="72" required></div>
            </div>
            <p id="password-help" class="small-muted mb-4">Use at least 8 characters with uppercase and lowercase letters and a number.</p>
            <button class="btn btn-primary w-100" type="submit">Create account</button>
            <p class="small-muted mt-3 mb-0 text-center">Email verification is required before accessing your dashboard.</p>
        </form>
    </div>
</div>
@endsection
