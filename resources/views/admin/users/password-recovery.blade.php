@extends('layouts.admin')
@section('title', 'Request password recovery')
@section('content')
<div class="card">
    <div class="card-body">
        <h1 class="h3">Request password recovery</h1>
        <p>Request a reset link for {{ $target->name }}. The link goes to the user's registered email address.</p>
        <form method="POST" action="{{ route('admin.users.password-recovery.store', $target) }}">
            @csrf
            <label class="form-label" for="reason">Administrative reason</label>
            <textarea class="form-control mb-2" id="reason" name="reason" minlength="10" maxlength="500" required>{{ old('reason') }}</textarea>
            @error('reason')<p class="text-danger">{{ $message }}</p>@enderror
            <label class="form-label" for="current_password">Your administrator password</label>
            <input class="form-control mb-2" id="current_password" name="current_password" type="password" autocomplete="current-password" required>
            @error('current_password')<p class="text-danger">{{ $message }}</p>@enderror
            <button class="btn btn-primary" type="submit">Request Reset Link</button>
            <a class="btn btn-outline-secondary" href="{{ route('admin.users.show', $target) }}">Back to User</a>
        </form>
    </div>
</div>
@endsection
