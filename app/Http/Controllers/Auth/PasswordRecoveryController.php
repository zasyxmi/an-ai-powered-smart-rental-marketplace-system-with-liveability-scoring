<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RegisterRequest;
use App\Jobs\RequestPasswordRecovery;
use App\Services\PasswordRecoveryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

class PasswordRecoveryController extends Controller
{
    public function forgot(): View
    {
        return view('auth.forgot-password');
    }

    public function send(Request $request): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'email', 'max:255']]);

        try {
            Bus::dispatch(new RequestPasswordRecovery(Str::lower(trim($data['email'])), now()->timestamp));
        } catch (Throwable) {
            Log::warning('password_recovery.queue_unavailable');
        }

        return back()->with('status', 'If an eligible account exists for this email address, a password reset link will be sent.');
    }

    public function form(): Response
    {
        return $this->resetPage();
    }

    public function update(Request $request, PasswordRecoveryService $recovery): Response|RedirectResponse
    {
        $body = $request->request->all();
        $email = $body['email'] ?? null;
        $token = $body['recovery_token'] ?? null;
        $credentials = Validator::make(['email' => $email, 'token' => $token], [
            'email' => ['required', 'string', 'email', 'max:255'],
            'token' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
        ]);
        $invalidLink = 'This reset link is invalid or expired. Request a new link to continue.';
        if ($credentials->fails()) {
            return $this->resetPage(error: $invalidLink, status: 422);
        }

        $password = Validator::make($request->request->all(), ['password' => (new RegisterRequest)->rules()['password']]);
        if ($password->fails()) {
            return $this->resetPage($email, $token, $password->errors()->first('password'), 422);
        }

        try {
            if (! $recovery->reset(Str::lower(trim($email)), $token, $password->validated()['password'])) {
                return $this->resetPage(error: $invalidLink, status: 422);
            }
        } catch (Throwable) {
            Log::warning('password_recovery.reset_failed');

            return $this->resetPage($email, $token, 'Password reset is temporarily unavailable. Please try again later.', 503);
        }

        return redirect()->route('login')->with('status', 'Your password was updated. Log in with your new password.');
    }

    private function resetPage(string $email = '', #[\SensitiveParameter] string $token = '', ?string $error = null, int $status = 200): Response
    {
        return response()->view('auth.reset-password', compact('email', 'token', 'error'), $status, [
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
