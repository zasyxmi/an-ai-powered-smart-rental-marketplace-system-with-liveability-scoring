<?php

namespace App\Services;

use App\Mail\EmailVerificationOtp;
use App\Models\OtpVerification;
use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Throwable;

class EmailOtpService
{
    public const EXPIRY_MINUTES = 5;

    public const MAX_ATTEMPTS = 5;

    public const RESEND_SECONDS = 60;

    public const MAX_SENDS_PER_HOUR = 5;

    public function issue(User $actor): bool
    {
        [$user, $challenge, $code] = DB::transaction(function () use ($actor): array {
            $user = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $this->ensureEligible($user);
            if ($user->hasVerifiedEmail()) {
                throw ValidationException::withMessages(['otp' => 'This email address has already been verified.']);
            }

            $last = $user->otpVerifications()->orderByDesc('id')->lockForUpdate()->first();
            $wait = $last?->created_at ? max(0, $last->created_at->timestamp + self::RESEND_SECONDS - now()->timestamp) : 0;
            if ($wait > 0) {
                throw ValidationException::withMessages(['resend' => 'Please wait '.$wait.' seconds before requesting another code.']);
            }
            $key = 'email-otp-send:'.$user->id;
            if (RateLimiter::tooManyAttempts($key, self::MAX_SENDS_PER_HOUR)) {
                throw ValidationException::withMessages(['resend' => 'You have requested too many codes. Please try again later.']);
            }

            do {
                $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            } while ($last && Hash::check($code, $last->otp_hash));

            $user->otpVerifications()->whereNull('verified_at')->where('expires_at', '>', now())
                ->update(['expires_at' => now()]);
            $challenge = new OtpVerification;
            $challenge->user()->associate($user);
            $challenge->otp_hash = $code;
            $challenge->expires_at = now()->addMinutes(self::EXPIRY_MINUTES);
            $challenge->attempts = 0;
            $challenge->save();
            RateLimiter::hit($key, 3600);

            return [$user, $challenge, $code];
        });

        try {
            Mail::to($user->email)->send(new EmailVerificationOtp($code, $user->name));

            return true;
        } catch (Throwable) {
            /** Transport diagnostics can contain credentials, so they are deliberately not logged or exposed. */
            DB::transaction(function () use ($user, $challenge): void {
                User::whereKey($user->id)->lockForUpdate()->firstOrFail();
                OtpVerification::whereKey($challenge->id)->whereNull('verified_at')->update(['expires_at' => now()]);
            });

            return false;
        }
    }

    public function verify(User $actor, #[\SensitiveParameter] string $code): void
    {
        $result = DB::transaction(function () use ($actor, $code): User|string {
            $user = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $this->ensureEligible($user);
            if ($user->hasVerifiedEmail()) {
                return 'This email address has already been verified. Codes cannot be reused.';
            }

            $challenge = $user->otpVerifications()->orderByDesc('id')->lockForUpdate()->first();
            if (! $challenge || $challenge->verified_at !== null) {
                return 'No unused verification code is available. Please request a new code.';
            }
            if ($challenge->attempts >= self::MAX_ATTEMPTS) {
                return 'You have reached the 5-attempt limit. Please request a new code.';
            }
            if ($challenge->expires_at->lessThanOrEqualTo(now())) {
                return 'This code has expired. Please request a new code.';
            }

            $challenge->attempts++;
            if (! Hash::check($code, $challenge->otp_hash)) {
                $remaining = self::MAX_ATTEMPTS - $challenge->attempts;
                if ($remaining === 0) {
                    $challenge->expires_at = now();
                }
                $challenge->save();

                return $remaining === 0
                    ? 'You have reached the 5-attempt limit. Please request a new code.'
                    : 'The verification code is incorrect. You have '.$remaining.' attempts remaining.';
            }

            $challenge->verified_at = now();
            $challenge->save();
            $user->markEmailAsVerified();
            $user->otpVerifications()->whereKeyNot($challenge->id)->whereNull('verified_at')
                ->where('expires_at', '>', now())->update(['expires_at' => now()]);

            return $user;
        });

        if (is_string($result)) {
            /** Return errors after the transaction commits so failed-attempt counters are retained. */
            throw ValidationException::withMessages(['otp' => $result]);
        }

        $actor->refresh();
        event(new Verified($result));
    }

    private function ensureEligible(User $user): void
    {
        abort_unless(in_array($user->role, ['tenant', 'landlord'], true), 403);
        abort_unless($user->account_status === 'active', 403);
    }
}
