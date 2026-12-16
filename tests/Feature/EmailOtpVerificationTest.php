<?php

namespace Tests\Feature;

use App\Mail\EmailVerificationOtp;
use App\Models\OtpVerification;
use App\Models\User;
use App\Services\EmailOtpService;
use Illuminate\Auth\Events\Verified;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Mail\PendingMail;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class EmailOtpVerificationTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            throw new RuntimeException('OTP tests require SQLite :memory:, never smart_rental.');
        }
        Mail::fake();
        Notification::fake();
        $this->travelTo('2026-10-13 12:00:00');
    }

    private function challenge(User $user, string $code = '654321', int $attempts = 0): OtpVerification
    {
        return OtpVerification::factory()->for($user, 'user')->create([
            'otp_hash' => $code, 'expires_at' => now()->addMinutes(5),
            'attempts' => $attempts, 'verified_at' => null,
        ]);
    }

    public function test_registration_generates_a_hashed_code_and_dispatches_mail(): void
    {
        $this->post('/register', [
            'name' => 'Nur Aisyah', 'email' => 'otp.user@example.test', 'phone' => '0123456789',
            'role' => 'tenant', 'password' => 'SecurePassword123', 'password_confirmation' => 'SecurePassword123',
        ])->assertRedirectToRoute('verification.notice');

        $user = User::where('email', 'otp.user@example.test')->sole();
        $challenge = $user->otpVerifications()->sole();
        $mail = Mail::sent(EmailVerificationOtp::class)->sole();

        $this->assertMatchesRegularExpression('/^[0-9]{6}$/', $mail->code);
        $this->assertTrue(Hash::check($mail->code, $challenge->otp_hash));
        $this->assertNotSame($mail->code, $challenge->getRawOriginal('otp_hash'));
        $this->assertSame(now()->addMinutes(5)->timestamp, $challenge->expires_at->timestamp);
        $this->assertSame(0, $challenge->attempts);
        $this->assertNull($challenge->verified_at);
        $this->assertNull($user->email_verified_at);
        $this->assertArrayNotHasKey('otp_hash', $challenge->toArray());
        Mail::assertSent(EmailVerificationOtp::class, fn ($sent): bool => $sent->hasTo($user->email));
        Mail::assertSentCount(1);
        $this->assertSessionHasNoPlaintextCode();
    }

    private function assertSessionHasNoPlaintextCode(): void
    {
        $this->assertArrayNotHasKey('otp', session()->get('_old_input', []));
    }

    public static function roles(): array
    {
        return ['tenant' => ['tenant'], 'landlord' => ['landlord']];
    }

    #[DataProvider('roles')]
    public function test_correct_code_verifies_the_email_and_unlocks_the_right_dashboard(string $role): void
    {
        $user = User::factory()->unverified()->create(['role' => $role]);
        $challenge = $this->challenge($user);
        Event::fake([Verified::class]);
        $this->actingAs($user)->get('/'.$role.'/dashboard')->assertRedirectToRoute('verification.notice');
        $beforeId = session()->getId();

        $this->post('/email/verify', ['otp' => '654321'])->assertRedirectToRoute($role.'.dashboard')
            ->assertSessionHas('status', 'Your email address has been verified successfully.');

        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        $this->assertNotNull($challenge->fresh()->verified_at);
        $this->assertSame(1, $challenge->fresh()->attempts);
        $this->assertNotSame($beforeId, session()->getId());
        Event::assertDispatched(Verified::class, fn (Verified $event): bool => $event->user->id === $user->id);
        $this->get('/'.$role.'/dashboard')->assertOk();
        $this->get('/'.($role === 'tenant' ? 'landlord' : 'tenant').'/dashboard')->assertForbidden();
        $this->get('/admin/dashboard')->assertForbidden();
        Mail::assertNothingSent();
    }

    public function test_incorrect_code_commits_failed_attempts_without_verifying(): void
    {
        $user = User::factory()->unverified()->create();
        $challenge = $this->challenge($user);

        $this->actingAs($user)->post('/email/verify', ['otp' => '111111'])
            ->assertSessionHasErrors(['otp' => 'The verification code is incorrect. You have 4 attempts remaining.'])
            ->assertSessionMissing('_old_input.otp');

        $this->assertSame(1, $challenge->fresh()->attempts);
        $this->assertNull($challenge->fresh()->verified_at);
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
        $this->get('/tenant/dashboard')->assertRedirectToRoute('verification.notice');
    }

    public function test_code_expires_at_exactly_five_minutes(): void
    {
        $user = User::factory()->unverified()->create();
        $challenge = $this->challenge($user);
        $this->travel(5)->minutes();

        $this->actingAs($user)->post('/email/verify', ['otp' => '654321'])
            ->assertSessionHasErrors(['otp' => 'This code has expired. Please request a new code.']);

        $this->assertSame(0, $challenge->fresh()->attempts);
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_successfully_used_code_cannot_be_reused(): void
    {
        $user = User::factory()->unverified()->create();
        $challenge = $this->challenge($user);
        Event::fake([Verified::class]);
        $this->actingAs($user)->post('/email/verify', ['otp' => '654321'])->assertRedirectToRoute('tenant.dashboard');
        $verifiedAt = $user->fresh()->email_verified_at->timestamp;

        $this->post('/email/verify', ['otp' => '654321'])
            ->assertSessionHasErrors(['otp' => 'This email address has already been verified. Codes cannot be reused.']);

        $this->assertSame($verifiedAt, $user->fresh()->email_verified_at->timestamp);
        $this->assertSame(1, $challenge->fresh()->attempts);
        Event::assertDispatchedTimes(Verified::class, 1);
    }

    public function test_missing_challenge_requires_a_new_code(): void
    {
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)->post('/email/verify', ['otp' => '654321'])
            ->assertSessionHasErrors(['otp' => 'No unused verification code is available. Please request a new code.']);

        $this->assertFalse($user->fresh()->hasVerifiedEmail());
        $this->assertDatabaseCount('otp_verifications', 0);
    }

    public static function malformedCodes(): array
    {
        return [
            'too short' => ['12345'], 'too long' => ['1234567'], 'letters' => ['ABCDEF'],
            'scientific notation' => ['1e0000'], 'array' => [['123456']], 'integer' => [123456], 'empty' => [''],
        ];
    }

    #[DataProvider('malformedCodes')]
    public function test_malformed_codes_are_rejected_without_consuming_attempts(mixed $code): void
    {
        $user = User::factory()->unverified()->create();
        $challenge = $this->challenge($user);

        $this->actingAs($user)->post('/email/verify', ['otp' => $code])
            ->assertSessionHasErrors('otp')->assertSessionMissing('_old_input.otp');

        $this->assertSame(0, $challenge->fresh()->attempts);
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_leading_zero_code_is_preserved_and_validated_as_a_string(): void
    {
        $user = User::factory()->unverified()->create();
        $this->challenge($user, '012345');

        $this->actingAs($user)->post('/email/verify', ['otp' => '012345'])->assertRedirectToRoute('tenant.dashboard');

        $this->assertTrue($user->fresh()->hasVerifiedEmail());
    }

    public function test_five_failed_attempts_exhaust_the_code_even_if_the_next_code_is_correct(): void
    {
        $user = User::factory()->unverified()->create();
        $challenge = $this->challenge($user);
        $this->actingAs($user);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->post('/email/verify', ['otp' => '111111'])->assertSessionHasErrors('otp');
            $this->assertSame($attempt, $challenge->fresh()->attempts);
        }
        $this->post('/email/verify', ['otp' => '654321'])
            ->assertSessionHasErrors(['otp' => 'You have reached the 5-attempt limit. Please request a new code.']);

        $this->assertSame(5, $challenge->fresh()->attempts);
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_correct_code_on_the_fifth_attempt_succeeds(): void
    {
        $user = User::factory()->unverified()->create();
        $challenge = $this->challenge($user, '654321', 4);

        $this->actingAs($user)->post('/email/verify', ['otp' => '654321'])->assertRedirectToRoute('tenant.dashboard');

        $this->assertSame(5, $challenge->fresh()->attempts);
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
    }

    public function test_resend_cooldown_is_enforced_at_59_seconds_and_releases_at_60(): void
    {
        $user = User::factory()->unverified()->create();
        app(EmailOtpService::class)->issue($user);
        $this->actingAs($user);
        $this->travel(59)->seconds();

        $this->post('/email/verification-notification')
            ->assertSessionHasErrors(['resend' => 'Please wait 1 seconds before requesting another code.']);
        $this->assertDatabaseCount('otp_verifications', 1);
        Mail::assertSentCount(1);

        $this->travel(1)->seconds();
        $this->post('/email/verification-notification')->assertRedirectToRoute('verification.notice')->assertSessionHasNoErrors();

        $this->assertDatabaseCount('otp_verifications', 2);
        Mail::assertSentCount(2);
    }

    public function test_resend_invalidates_all_previous_active_codes(): void
    {
        $user = User::factory()->unverified()->create();
        $old = $this->challenge($user, '123456');
        $last = $this->challenge($user, '654321');
        $this->travel(60)->seconds();

        $this->actingAs($user)->post('/email/verification-notification')->assertSessionHasNoErrors();

        $new = $user->otpVerifications()->orderByDesc('id')->first();
        $mail = Mail::sent(EmailVerificationOtp::class)->sole();
        $this->assertTrue($old->fresh()->expires_at->lessThanOrEqualTo(now()));
        $this->assertTrue($last->fresh()->expires_at->lessThanOrEqualTo(now()));
        $this->assertNull($old->fresh()->verified_at);
        $this->assertFalse(Hash::check('654321', $new->otp_hash));
        $this->assertTrue(Hash::check($mail->code, $new->otp_hash));
        $this->assertSame(0, $new->attempts);

        $this->post('/email/verify', ['otp' => '654321'])->assertSessionHasErrors('otp');
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
        $this->post('/email/verify', ['otp' => $mail->code])->assertRedirectToRoute('tenant.dashboard');
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
    }

    public function test_resend_recovers_from_an_exhausted_code(): void
    {
        $user = User::factory()->unverified()->create();
        $this->challenge($user, '654321', 5);
        $this->travel(60)->seconds();

        $this->actingAs($user)->post('/email/verification-notification')->assertSessionHasNoErrors();

        $mail = Mail::sent(EmailVerificationOtp::class)->sole();
        $this->post('/email/verify', ['otp' => $mail->code])->assertRedirectToRoute('tenant.dashboard');
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
    }

    public function test_hourly_send_limit_cannot_be_bypassed_by_waiting_for_cooldown(): void
    {
        $user = User::factory()->unverified()->create();
        $this->actingAs($user);
        for ($send = 0; $send < 5; $send++) {
            $this->post('/email/verification-notification')->assertSessionHasNoErrors();
            $this->travel(60)->seconds();
        }

        $this->post('/email/verification-notification')
            ->assertSessionHasErrors(['resend' => 'You have requested too many codes. Please try again later.']);

        $this->assertDatabaseCount('otp_verifications', 5);
        Mail::assertSentCount(5);
    }

    public function test_hourly_send_limit_releases_after_the_window(): void
    {
        $user = User::factory()->unverified()->create();
        RateLimiter::hit('email-otp-send:'.$user->id, 3600);
        for ($attempt = 1; $attempt < 5; $attempt++) {
            RateLimiter::hit('email-otp-send:'.$user->id, 3600);
        }
        $this->actingAs($user)->post('/email/verification-notification')->assertSessionHasErrors('resend');

        $this->travel(3601)->seconds();

        $this->post('/email/verification-notification')->assertSessionHasNoErrors();
        Mail::assertSentCount(1);
    }

    public function test_resend_ip_rate_limit_blocks_repeated_requests(): void
    {
        $user = User::factory()->unverified()->create();
        $this->actingAs($user);

        for ($request = 0; $request < 10; $request++) {
            $this->post('/email/verification-notification')->assertRedirect();
        }

        $this->post('/email/verification-notification')->assertTooManyRequests();
        Mail::assertSentCount(1);
    }

    public function test_codes_are_bound_to_the_authenticated_account(): void
    {
        $owner = User::factory()->unverified()->create();
        $other = User::factory()->unverified()->create();
        $ownerCode = $this->challenge($owner, '123456');
        $otherCode = $this->challenge($other, '654321');

        $this->actingAs($owner)->post('/email/verify', ['otp' => '654321', 'user_id' => $other->id, 'email' => $other->email])
            ->assertSessionHasErrors('otp');

        $this->assertSame(1, $ownerCode->fresh()->attempts);
        $this->assertSame(0, $otherCode->fresh()->attempts);
        $this->assertFalse($other->fresh()->hasVerifiedEmail());
        $this->assertFalse($owner->fresh()->hasVerifiedEmail());
    }

    public function test_resend_ignores_unrelated_email_and_user_identifiers(): void
    {
        $owner = User::factory()->unverified()->create();
        $other = User::factory()->unverified()->create();

        $this->actingAs($owner)->post('/email/verification-notification', ['email' => $other->email, 'user_id' => $other->id])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, $owner->otpVerifications()->count());
        $this->assertSame(0, $other->otpVerifications()->count());
        Mail::assertSent(EmailVerificationOtp::class, fn ($mail): bool => $mail->hasTo($owner->email) && ! $mail->hasTo($other->email));
    }

    public function test_verified_accounts_cannot_request_new_codes(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/email/verification-notification')->assertSessionHasErrors('otp');

        $this->assertDatabaseCount('otp_verifications', 0);
        Mail::assertNothingSent();
        $this->get('/email/verify')->assertRedirectToRoute('dashboard');
    }

    public static function otpEndpoints(): array
    {
        return ['notice' => ['GET', '/email/verify'], 'verify' => ['POST', '/email/verify'], 'resend' => ['POST', '/email/verification-notification']];
    }

    #[DataProvider('otpEndpoints')]
    public function test_guests_cannot_access_otp_endpoints(string $method, string $path): void
    {
        $this->call($method, $path, ['otp' => '654321'])->assertRedirectToRoute('login');

        Mail::assertNothingSent();
    }

    #[DataProvider('otpEndpoints')]
    public function test_suspended_accounts_are_blocked_from_otp_endpoints(string $method, string $path): void
    {
        $user = User::factory()->unverified()->create(['account_status' => 'suspended']);

        $this->actingAs($user)->call($method, $path, ['otp' => '654321'])->assertRedirectToRoute('login');

        $this->assertGuest();
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
        Mail::assertNothingSent();
    }

    public function test_admin_accounts_cannot_use_public_otp_actions(): void
    {
        $user = User::factory()->admin()->unverified()->create();

        $this->actingAs($user)->post('/email/verify', ['otp' => '654321'])->assertForbidden();
        $this->post('/email/verification-notification')->assertForbidden();
        $this->assertDatabaseCount('otp_verifications', 0);
        Mail::assertNothingSent();
    }

    public function test_delivery_failure_expires_the_unsent_code_without_exposing_diagnostics(): void
    {
        $user = User::factory()->unverified()->create();
        Exceptions::fake();
        Log::spy();
        $pending = \Mockery::mock(PendingMail::class);
        $pending->shouldReceive('send')->once()->andThrow(new RuntimeException('Private transport diagnostic'));
        Mail::shouldReceive('to')->once()->with($user->email)->andReturn($pending);

        $this->actingAs($user)->post('/email/verification-notification')
            ->assertRedirectToRoute('verification.notice')->assertSessionHasErrors([
                'resend' => 'We could not send your verification email. Please try resending after 60 seconds.',
            ]);

        $this->assertFalse($user->fresh()->hasVerifiedEmail());
        $this->assertTrue($user->otpVerifications()->sole()->expires_at->lessThanOrEqualTo(now()));
        $this->assertStringNotContainsString('Private transport diagnostic', json_encode(session()->all()));
        Exceptions::assertNothingReported();
        Log::shouldNotHaveReceived('error');
    }

    public function test_email_content_has_code_expiry_and_escaped_name(): void
    {
        $mail = new EmailVerificationOtp('012345', '<script>unsafe</script>');

        $mail->assertSeeInHtml('012345');
        $mail->assertSeeInText('012345');
        $mail->assertSeeInHtml('5 minutes');
        $this->assertStringContainsString('&lt;script&gt;', $mail->render());
        $this->assertStringNotContainsString('<script>unsafe</script>', $mail->render());
    }

    public function test_page_displays_expiry_cooldown_and_never_displays_the_code(): void
    {
        $user = User::factory()->unverified()->create();
        $this->challenge($user, '654321');

        $this->actingAs($user)->get('/email/verify')->assertOk()
            ->assertSeeText('5 minutes')->assertSeeText('5 verification attempts remaining.')
            ->assertSeeText('Resend available in 60 seconds')
            ->assertSee('autocomplete="one-time-code"', false)->assertDontSee('654321', false);
    }

    public function test_consumed_record_does_not_verify_an_unverified_account(): void
    {
        $user = User::factory()->unverified()->create();
        $record = $this->challenge($user);
        $record->verified_at = now();
        $record->save();

        $this->actingAs($user)->post('/email/verify', ['otp' => '654321'])->assertSessionHasErrors('otp');

        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }
}
