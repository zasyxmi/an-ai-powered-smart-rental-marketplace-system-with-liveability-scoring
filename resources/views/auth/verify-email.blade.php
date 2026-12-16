@extends('layouts.app')
@section('title', 'Verify your email')
@section('content')
<div class="auth-panel p-4 p-md-5 mx-auto" style="max-width:660px">
    <p class="eyebrow">One more step</p>
    <h1 class="h2">Email verification required</h1>
    <p class="text-secondary mt-3">Enter the six-digit code sent to <strong class="text-break">{{ auth()->user()->email }}</strong>. Verification unlocks your {{ auth()->user()->role }} dashboard.</p>

    @if ($errors->any())
        <div class="alert alert-danger" role="alert">
            @foreach ($errors->all() as $message)<div>{{ $message }}</div>@endforeach
        </div>
    @endif

    @if ($canVerify)
        <div class="alert alert-light border small mb-4">
            This code is valid for <strong>5 minutes</strong>.
            It expires at <strong>{{ $expiresAt->copy()->timezone('Asia/Kuala_Lumpur')->format('g:i A') }}</strong> (Malaysia time).
            <span class="d-block mt-1">{{ $attemptsRemaining }} verification attempts remaining.</span>
        </div>
    @else
        <div class="alert alert-warning small mb-4" role="status">No active code is available. Request a new code below. Each code expires after 5 minutes and allows up to 5 attempts.</div>
    @endif

    <form method="POST" action="{{ route('verification.verify') }}">
        @csrf
        <label class="form-label" for="otp">Six-digit verification code</label>
        <input id="otp" name="otp" type="text" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" minlength="6" maxlength="6" required autofocus
            class="form-control form-control-lg text-center @error('otp') is-invalid @enderror"
            style="letter-spacing:.35em;font-variant-numeric:tabular-nums" aria-describedby="otp-help" @error('otp') aria-invalid="true" @enderror>
        <p id="otp-help" class="small-muted mt-2">Use the latest code in your email. Never share it with anyone.</p>
        <button class="btn btn-primary w-100 mt-2" type="submit" @disabled(! $canVerify)>Verify email</button>
    </form>

    <div class="border-top mt-4 pt-4">
        <p class="small-muted mb-3">Didn't receive the code? Check your junk or spam folder, or request another email.</p>
        <form method="POST" action="{{ route('verification.send') }}">
            @csrf
            <button id="resend-otp" type="submit" class="btn btn-outline-secondary w-100" @disabled($resendSeconds > 0)>
                <span id="resend-label">{{ $resendSeconds > 0 ? 'Resend available in '.$resendSeconds.' seconds' : 'Resend verification code' }}</span>
            </button>
        </form>
        <p class="small-muted mt-2 mb-0" id="resend-help" aria-live="polite">Wait 60 seconds between requests. A new code replaces all previous active codes.</p>
    </div>
</div>
@endsection
@section('scripts')
@if ($resendSeconds > 0)
<script>
(() => {
    const button = document.getElementById('resend-otp');
    const label = document.getElementById('resend-label');
    const started = performance.now();
    const initialSeconds = {{ (int) $resendSeconds }};
    const tick = () => {
        const remaining = Math.max(0, initialSeconds - Math.floor((performance.now() - started) / 1000));
        button.disabled = remaining > 0;
        label.textContent = remaining > 0 ? 'Resend available in ' + remaining + ' seconds' : 'Resend verification code';
        if (remaining > 0) window.setTimeout(tick, 1000);
    };
    tick();
})();
</script>
@endif
@endsection
