@extends('layouts.app')
@section('title', 'Reset password')
@section('content')
<div class="auth-panel mx-auto">
    <div class="auth-body">
        <h1 class="h2">Reset your password</h1>
        <p class="text-secondary">Choose at least eight characters with uppercase and lowercase letters and a number.</p>
        @if ($error)<p class="alert alert-danger" role="alert">{{ $error }}</p>@endif
        <p id="reset-link-missing" class="alert alert-info" hidden>Open the link from your recovery email, or request a new link below.</p>
        <noscript><p class="alert alert-info">Enable JavaScript to open the recovery link.</p></noscript>
        <form id="password-reset" method="POST" action="{{ route('password.update') }}">
            @csrf
            <input type="hidden" name="email" value="{{ $email }}">
            <input type="hidden" name="recovery_token" value="{{ $token }}">
            <fieldset @disabled($token === '')>
                <label class="form-label" for="password">New password</label>
                <input class="form-control mb-3" id="password" type="password" name="password" autocomplete="new-password" minlength="8" maxlength="72" required>
                <label class="form-label" for="password_confirmation">Confirm new password</label>
                <input class="form-control mb-3" id="password_confirmation" type="password" name="password_confirmation" autocomplete="new-password" required>
                <button class="btn btn-primary" type="submit">Reset Password</button>
            </fieldset>
        </form>
        <a class="d-inline-block mt-3" href="{{ route('password.request') }}">Request a new link</a>
    </div>
</div>
<script>
    (() => {
        const form = document.getElementById('password-reset');
        const fragment = new URLSearchParams(window.location.hash.slice(1));
        if (window.location.hash) {
            window.history.replaceState(null, '', window.location.pathname);
        }
        if (/^[a-f0-9]{64}$/.test(fragment.get('token') ?? '') && fragment.get('email')) {
            form.elements.namedItem('email').value = fragment.get('email');
            form.elements.namedItem('recovery_token').value = fragment.get('token');
        }
        const hasToken = Boolean(form.elements.namedItem('recovery_token').value);
        form.querySelector('fieldset').disabled = !hasToken;
        document.getElementById('reset-link-missing').hidden = hasToken;
    })();
</script>
@endsection
