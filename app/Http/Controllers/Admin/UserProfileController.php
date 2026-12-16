<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateProfileRequest;
use App\Models\User;
use App\Services\AdminAuditService;
use App\Services\AdminProfileEditService;
use App\Services\ProfilePhotoService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;

class UserProfileController extends Controller
{
    public function edit(Request $request, string $user, AdminAuditService $audit, AdminProfileEditService $profiles, ProfilePhotoService $photos): View|Response|JsonResponse
    {
        $target = $this->target($user);
        if (! $audit->available()) {
            return $this->unavailable($request, $target->id);
        }

        return view('admin.users.edit', [
            'targetId' => $target->id,
            'profile' => $target->only(['name', 'phone', 'email', 'role']),
            'photoUrl' => $photos->ownedPath($target->id, $target->profile_photo_path) ? route('admin.users.avatar', $target->id) : null,
            'revision' => $profiles->revision($request->user(), $target),
        ]);
    }

    public function update(Request $request, string $user, AdminAuditService $audit, AdminProfileEditService $profiles): RedirectResponse|Response|JsonResponse
    {
        $target = $this->target($user);
        if (! $audit->available()) {
            return $this->unavailable($request, $target->id);
        }

        $body = $request->isJson() ? $request->json()->all() : $request->request->all();
        $request->query->replace([]);
        $request->replace(Arr::only($body, ['name', 'phone', 'reason', 'acknowledged', 'current_password', 'revision']));

        if (is_string($request->input('phone'))) {
            $phone = preg_replace('/[\s()\-]/', '', $request->input('phone'));
            $request->merge(['phone' => $phone === '' ? null : $phone]);
        }
        foreach (['name', 'reason'] as $field) {
            if (is_string($request->input($field))) {
                $request->merge([$field => trim($request->input($field))]);
            }
        }

        $rules = (new UpdateProfileRequest)->rules();
        $rules['phone'] = ['present', 'nullable', ...array_diff($rules['phone'], ['required'])];
        $input = $request->validate($rules + [
            'reason' => ['required', 'string', 'min:10', 'max:500'],
            'acknowledged' => ['accepted'],
            'current_password' => ['required', 'string', 'max:72'],
            'revision' => ['required', 'string', 'max:2048'],
        ], [
            'phone.regex' => 'Enter a valid phone number with 8 to 15 digits, such as +60123456789.',
            'acknowledged.accepted' => 'Confirm that you verified the requested change through the support process.',
        ]);

        $result = $profiles->update($request->user(), $target, ['name' => $input['name'], 'phone' => $input['phone']],
            $input['reason'], $input['revision'], $input['current_password']);

        $message = match (true) {
            ! $result['changed'] => 'No profile changes were needed.',
            ! $result['notified'] => 'Profile updated and audited. The in-app notification could not be delivered.',
            default => 'Profile updated successfully.',
        };

        return redirect()->route('admin.users.show', $target->id)->with('status', $message);
    }

    private function target(string $user): User
    {
        Gate::authorize('viewAny', User::class);
        $id = filter_var($user, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_if($id === false, 404);
        $target = User::marketplaceAccounts()->select(['id', 'role', 'account_status', 'name', 'email', 'phone', 'updated_at', 'profile_photo_path'])->findOrFail($id);
        Gate::authorize('update', $target);

        return $target;
    }

    private function unavailable(Request $request, int $targetId): Response|JsonResponse
    {
        $message = 'Profile editing is unavailable until administrator audit storage is ready.';

        return $request->expectsJson()
            ? response()->json(['message' => $message], 503)
            : response()->view('admin.users.edit-unavailable', compact('message', 'targetId'), 503);
    }
}
