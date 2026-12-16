@extends('layouts.app')
@section('title', 'My Profile')
@section('content')
<header class="mb-4"><h1 class="h2">My Profile</h1><p class="text-secondary mb-0">Manage your personal details and account security.</p></header>
<div class="row g-4 profile-settings">
    <aside class="col-lg-4"><section class="property-panel h-100">
        <div class="text-center mb-4"><x-avatar :user="$user" :size="104" data-profile-avatar/>
            <img data-photo-preview hidden class="profile-photo-preview mt-3" alt="Selected profile photo preview">
            <h2 class="h4 mt-3 text-break">{{ $user->name }}</h2><p class="text-secondary mb-2">{{ ucfirst($user->role) }}</p>
            <p class="small mb-2">Member since {{ $user->created_at?->format('M Y') ?? 'Not recorded' }}</p>
            <span class="badge text-bg-{{ $user->hasVerifiedEmail() ? 'success' : 'secondary' }}">{{ $user->hasVerifiedEmail() ? 'Email verified' : 'Email not verified' }}</span>
        </div>
        <form method="POST" enctype="multipart/form-data" action="{{ route($user->role.'.profile.photo') }}" data-profile-form>@csrf
            <label class="form-label" for="profile-photo">Change Photo</label><input class="form-control @error('photo') is-invalid @enderror" type="file" id="profile-photo" name="photo" accept="image/jpeg,image/png,image/webp" required data-photo-input aria-describedby="photo-help">
            <p class="small text-secondary mt-2" id="photo-help">JPEG, PNG or WebP · Up to 2 MB · 32–4096 pixels per side.</p>
            @error('photo')<p class="text-danger small" role="alert">{{ $message }}</p>@enderror
            <button class="btn btn-primary w-100" type="submit">Save Photo</button>
        </form>
        @if($user->profilePhotoUrl())<form class="mt-2" method="POST" action="{{ route($user->role.'.profile.photo.remove') }}" data-profile-form>@csrf @method('DELETE')<button class="btn btn-outline-danger w-100" type="submit">Remove Photo</button></form>@endif
    </section></aside>
    <div class="col-lg-8">
        <section class="property-panel mb-4"><h2 class="h5 mb-3">Personal Information</h2>
            <form method="POST" action="{{ route($user->role.'.profile.update') }}" data-profile-form>@csrf @method('PATCH')
                <div class="mb-3"><label class="form-label" for="profile-name">Full Name</label><input class="form-control @error('name') is-invalid @enderror" name="name" id="profile-name" autocomplete="name" maxlength="255" value="{{ old('name', $user->name) }}" required>@error('name')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
                <div class="mb-3"><label class="form-label" for="profile-email">Email Address</label><input class="form-control" id="profile-email" type="email" value="{{ $user->email }}" readonly autocomplete="email"></div>
                <div class="mb-3"><label class="form-label" for="profile-phone">Phone Number</label><input class="form-control @error('phone') is-invalid @enderror" name="phone" id="profile-phone" type="tel" autocomplete="tel" maxlength="25" value="{{ old('phone', $user->phone) }}" required>@error('phone')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
                <button class="btn btn-primary" type="submit">Save Changes</button>
            </form>
        </section>
        <section class="property-panel"><h2 class="h5 mb-3">Account Security</h2>
            <form method="POST" action="{{ route($user->role.'.profile.password') }}" data-profile-form>@csrf @method('PUT')
                @foreach(['current_password' => 'Current Password', 'password' => 'New Password', 'password_confirmation' => 'Confirm New Password'] as $field => $label)
                <div class="mb-3"><label class="form-label" for="{{ $field }}">{{ $label }}</label><div class="input-group"><input class="form-control @error($field) is-invalid @enderror" type="password" name="{{ $field }}" id="{{ $field }}" autocomplete="{{ $field === 'current_password' ? 'current-password' : 'new-password' }}" maxlength="72" required><button class="btn btn-outline-secondary" type="button" data-password-toggle="{{ $field }}" aria-controls="{{ $field }}" aria-label="Show {{ strtolower($label) }}" aria-pressed="false">Show</button></div>@error($field)<p class="text-danger small mt-1" role="alert">{{ $message }}</p>@enderror</div>
                @endforeach
                <p class="small text-secondary">Use at least 8 characters with uppercase, lowercase and a number.</p>
                <button class="btn btn-primary" type="submit">Update Password</button>
            </form>
        </section>
    </div>
</div>
@endsection
@push('scripts')<script src="{{ asset('js/profile-settings.js') }}" defer></script>@endpush
