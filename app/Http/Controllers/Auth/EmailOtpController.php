<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\VerifyEmailOtpRequest;
use App\Services\EmailOtpService;
use App\Services\PropertyApplicationRedirect;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class EmailOtpController extends Controller
{
    public function verify(VerifyEmailOtpRequest $request, EmailOtpService $otp, PropertyApplicationRedirect $destination): RedirectResponse
    {
        $otp->verify($request->user(), $request->validated('otp'));
        $request->session()->regenerate();

        return redirect()->to($destination->pull($request) ?? route($request->user()->role.'.dashboard'))
            ->with('status', 'Your email address has been verified successfully.');
    }

    public function resend(Request $request, EmailOtpService $otp): RedirectResponse
    {
        if (! $otp->issue($request->user())) {
            return redirect()->route('verification.notice')->withErrors([
                'resend' => 'We could not send your verification email. Please try resending after 60 seconds.',
            ]);
        }

        return redirect()->route('verification.notice')->with('status', 'A new verification code has been sent. Please use the latest code in your email.');
    }
}
