<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateProfilePasswordRequest;
use App\Http\Requests\UpdateProfilePhotoRequest;
use App\Http\Requests\UpdateProfileRequest;
use App\Models\ChatThread;
use App\Models\RentalApplication;
use App\Models\User;
use App\Notifications\AdminAccountStatusChanged;
use App\Notifications\AdminProfileUpdated;
use App\Notifications\PropertyModerated;
use App\Services\ProfilePhotoService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProfileController extends Controller
{
    public function edit(Request $request): View
    {
        return view('profile.edit', ['user' => $request->user()]);
    }

    public function acknowledgeAdminUpdate(Request $request, string $notification): RedirectResponse
    {
        $user = $request->user();
        $types = [AdminProfileUpdated::class, AdminAccountStatusChanged::class];
        if ($user->role === User::ROLE_LANDLORD) {
            $types[] = PropertyModerated::class;
        }
        $user->notifications()->whereIn('type', $types)->whereKey($notification)->firstOrFail()->markAsRead();

        return redirect()->route($user->role.'.profile.edit');
    }

    public function update(UpdateProfileRequest $request): RedirectResponse
    {
        $request->user()->fill($request->safe()->only(['name', 'phone']))->save();

        return back()->with('status', 'Profile updated successfully.');
    }

    public function password(UpdateProfilePasswordRequest $request): RedirectResponse
    {
        $user = $request->user();
        $user->forceFill(['password' => $request->validated('password'), 'remember_token' => Str::random(60)])->save();
        Auth::logoutOtherDevices($request->validated('password'));
        $request->session()->regenerate();

        return back()->with('status', 'Password updated successfully.');
    }

    public function photo(UpdateProfilePhotoRequest $request, ProfilePhotoService $photos): RedirectResponse
    {
        $photos->replace($request->user(), $request->file('photo'));

        return back()->with('status', 'Profile photo updated.');
    }

    public function removePhoto(Request $request, ProfilePhotoService $photos): RedirectResponse
    {
        $photos->replace($request->user(), null);

        return back()->with('status', 'Profile photo removed.');
    }

    public function image(Request $request, User $user, ProfilePhotoService $photos): StreamedResponse
    {
        $actor = $request->user();
        abort_unless($actor->id === $user->id || ($actor->role === 'tenant' && $user->role === 'landlord') || ($actor->role === 'landlord' && $user->role === 'tenant'), 404);
        $allowed = $actor->id === $user->id || ChatThread::where(function ($query) use ($actor, $user): void {
            $query->where('tenant_id', $actor->id)->where('landlord_id', $user->id);
        })->orWhere(function ($query) use ($actor, $user): void {
            $query->where('landlord_id', $actor->id)->where('tenant_id', $user->id);
        })->exists();
        if (! $allowed) {
            $tenant = $actor->role === 'tenant' ? $actor : $user;
            $landlord = $actor->role === 'landlord' ? $actor : $user;
            $allowed = RentalApplication::whereHas('tenantProfile', fn ($q) => $q->where('user_id', $tenant->id))
                ->whereHas('property.landlordProfile', fn ($q) => $q->where('user_id', $landlord->id))->exists();
        }
        $path = $user->getAttribute('profile_photo_path');
        abort_unless($allowed && $photos->ownedPath($user->id, $path) && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox"]);
    }
}
