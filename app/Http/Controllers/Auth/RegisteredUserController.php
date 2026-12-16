<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RegisterRequest;
use App\Models\User;
use App\Services\EmailOtpService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class RegisteredUserController extends Controller
{
    public function create(): View
    {
        return view('auth.register');
    }

    public function store(RegisterRequest $request, EmailOtpService $otp): RedirectResponse
    {
        $user = DB::transaction(function () use ($request): User {
            $user = new User($request->safe()->only(['name', 'email', 'phone', 'password']));
            $user->role = $request->validated('role');
            $user->account_status = 'active';
            $user->email_verified_at = null;
            $user->save();

            if ($user->role === 'tenant') {
                $user->tenantProfile()->create([]);
            } else {
                $user->landlordProfile()->create([]);
            }

            return $user;
        });

        $sent = $otp->issue($user);
        Auth::login($user);
        $request->session()->regenerate();

        if (! $sent) {
            return redirect()->route('verification.notice')->withErrors([
                'resend' => 'Your account has been created, but we could not send a verification email. Please try resending after 60 seconds.',
            ]);
        }

        return redirect()->route('verification.notice')->with('status', 'Your account has been created. A verification code has been sent to your email.');
    }
}
