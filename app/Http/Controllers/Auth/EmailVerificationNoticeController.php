<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\EmailOtpService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class EmailVerificationNoticeController extends Controller
{
    public function __invoke(Request $request): View|RedirectResponse
    {
        if ($request->user()->hasVerifiedEmail()) {
            return redirect()->route('dashboard');
        }

        abort_unless(in_array($request->user()->role, ['tenant', 'landlord'], true), 403);
        $challenge = $request->user()->otpVerifications()->orderByDesc('id')->first();
        $resendAt = $challenge?->created_at?->copy()->addSeconds(EmailOtpService::RESEND_SECONDS);

        return view('auth.verify-email', [
            'expiresAt' => $challenge?->expires_at,
            'resendAt' => $resendAt,
            'resendSeconds' => $resendAt ? max(0, $resendAt->timestamp - now()->timestamp) : 0,
            'canVerify' => $challenge && $challenge->verified_at === null
                && $challenge->attempts < EmailOtpService::MAX_ATTEMPTS && $challenge->expires_at->greaterThan(now()),
            'attemptsRemaining' => $challenge ? max(0, EmailOtpService::MAX_ATTEMPTS - $challenge->attempts) : 0,
        ]);
    }
}
