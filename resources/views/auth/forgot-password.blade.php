@extends('layouts.app')
@section('title', 'Forgot password')
@section('content')
<div class="auth-panel mx-auto">
    <div class="auth-body">
        <h1 class="h2">Forgot your password?</h1>
        <p class="text-secondary">Enter the email address registered with SmartRental.</p>
        <form method="POST" action="{{ route('password.email') }}">
            @csrf
            <label class="form-label" for="email">Registered email address</label>
            <input class="form-control @error('email') is-invalid @enderror" id="email" type="email" name="email" value="{{ old('email') }}" autocomplete="email" maxlength="255" required>
            @error('email')<p class="invalid-feedback">{{ $message }}</p>@enderror
            <button class="btn btn-primary mt-3" type="submit">Send Reset Link</button>
        </form>
        <a class="d-inline-block mt-3" href="{{ route('login') }}">Back to Login</a>
    </div>
</div>
@endsection
