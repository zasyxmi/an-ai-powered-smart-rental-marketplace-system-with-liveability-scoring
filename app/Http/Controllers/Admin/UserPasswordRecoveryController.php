<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\PasswordRecoveryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class UserPasswordRecoveryController extends Controller
{
    public function create(User $user): View
    {
        Gate::authorize('requestPasswordRecovery', $user);

        return view('admin.users.password-recovery', ['target' => $user]);
    }

    public function store(Request $request, User $user, PasswordRecoveryService $recovery): RedirectResponse
    {
        Gate::authorize('requestPasswordRecovery', $user);
        $data = Validator::make($request->request->all(), [
            'reason' => ['required', 'string', 'min:10', 'max:500'],
            'current_password' => ['required', 'string', 'max:72'],
        ])->validate();

        if (strlen($data['current_password']) > 72 || str_contains($data['current_password'], "\0")) {
            throw ValidationException::withMessages(['current_password' => 'The current password is incorrect.']);
        }

        try {
            $requested = $recovery->request($user->email, $request->user(), $data['current_password'], $data['reason'], $user->id);
        } catch (ValidationException|HttpExceptionInterface $exception) {
            throw $exception;
        } catch (Throwable) {
            Log::warning('password_recovery.request_failed', ['source' => 'admin_assisted']);
            abort(503, 'Password recovery is temporarily unavailable.');
        }

        return redirect()->route('admin.users.show', $user)->with('status', $requested
            ? 'Password recovery was recorded. Ask the user to check their registered inbox.'
            : 'A reset link was requested recently. Please wait before requesting another.');
    }
}
