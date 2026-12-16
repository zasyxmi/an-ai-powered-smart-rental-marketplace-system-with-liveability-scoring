<?php

namespace Tests\Feature;

use App\Services\GmailApiService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GmailSendTestCommandTest extends TestCase
{
    private const RECIPIENT = 'explicit-recipient@example.test';

    private const PROMPT = 'Send exactly one Gmail API test email to explicit-recipient@example.test?';

    protected function setUp(): void
    {
        parent::setUp();
        app()->detectEnvironment(fn () => 'local');
        config(['gmail' => ['enabled' => true, 'sender_email' => 'sender@example.test', 'client_id' => 'synthetic-client',
            'client_secret' => 'synthetic-secret', 'refresh_token' => 'synthetic-refresh', 'timeout' => 20],
            'payment_reminders.email_enabled' => false, 'payment_reminders.enabled' => false]);
        Http::preventStrayRequests();
    }

    private function token(): array
    {
        return ['access_token' => 'synthetic-access', 'token_type' => 'Bearer', 'expires_in' => 3600, 'scope' => GmailApiService::SCOPE];
    }

    public function test_explicit_confirmed_recipient_receives_one_fake_test_message_with_reminders_disabled(): void
    {
        Queue::fake();
        Http::fake([GmailApiService::TOKEN_ENDPOINT => Http::response($this->token()),
            GmailApiService::SEND_ENDPOINT => Http::response(['id' => 'syntheticTestMessage'])]);
        $this->artisan('gmail:send-test', ['--to' => self::RECIPIENT])->expectsConfirmation(self::PROMPT, 'yes')
            ->expectsOutput('Gmail API accepted one test email. Inbox delivery or reading is not confirmed.')
            ->doesntExpectOutput('synthetic-secret')->doesntExpectOutput('synthetic-refresh')->doesntExpectOutput('synthetic-access')->assertSuccessful();
        Http::assertSent(fn ($request): bool => $request->url() === GmailApiService::TOKEN_ENDPOINT && $request['grant_type'] === 'refresh_token'
            && $request['client_id'] === 'synthetic-client' && $request['refresh_token'] === 'synthetic-refresh');
        Http::assertSent(function ($request): bool {
            if ($request->url() !== GmailApiService::SEND_ENDPOINT) {
                return false;
            }
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer synthetic-access'));
            $this->assertSame(['raw'], array_keys($request->data()));
            $mime = quoted_printable_decode(base64_decode(strtr($request['raw'], '-_', '+/')));
            $this->assertStringContainsString('To: '.self::RECIPIENT, $mime);
            $this->assertStringContainsString('From: sender@example.test', $mime);
            $this->assertStringContainsString('Subject: [TEST] Smart Rental Gmail API connection test', $mime);
            $this->assertStringContainsString('not a rental payment reminder', $mime);
            $this->assertStringNotContainsString('synthetic-secret', $mime);
            $this->assertStringNotContainsString('synthetic-refresh', $mime);

            return true;
        });
        Http::assertSentCount(2);
        Queue::assertNothingPushed();
        $this->assertFalse(config('payment_reminders.email_enabled'));
        $this->assertFalse(config('payment_reminders.enabled'));
    }

    #[DataProvider('invalidRecipients')]
    public function test_missing_or_invalid_recipient_is_rejected_without_http(?string $recipient): void
    {
        $this->artisan('gmail:send-test', $recipient === null ? [] : ['--to' => $recipient])->assertFailed();
        Http::assertNothingSent();
    }

    public static function invalidRecipients(): array
    {
        return [[null], [''], ['not-an-email'], ["valid@example.test\r\nBcc:other@example.test"], ['first@example.test,second@example.test']];
    }

    #[DataProvider('unready')]
    public function test_disabled_or_incomplete_gmail_does_not_prompt_or_send(string $key, mixed $value): void
    {
        config(['gmail.'.$key => $value]);
        $this->artisan('gmail:send-test', ['--to' => self::RECIPIENT])->assertFailed();
        Http::assertNothingSent();
    }

    public static function unready(): array
    {
        return [['enabled', false], ['client_id', null], ['client_secret', ''], ['refresh_token', null]];
    }

    public function test_oauth_failure_sends_no_email_and_exposes_no_provider_payload(): void
    {
        Http::fake([GmailApiService::TOKEN_ENDPOINT => Http::response(['error' => 'invalid_grant', 'error_description' => 'private-provider-detail'], 400)]);
        $this->artisan('gmail:send-test', ['--to' => self::RECIPIENT])->expectsConfirmation(self::PROMPT, 'yes')
            ->expectsOutput('Gmail test was not confirmed as accepted [oauth_invalid_grant]. No retry was made.')
            ->doesntExpectOutput('private-provider-detail')->assertFailed();
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request): bool => $request->url() === GmailApiService::SEND_ENDPOINT);
    }

    #[DataProvider('rejections')]
    public function test_gmail_rejection_is_not_retried(int $status): void
    {
        Http::fake([GmailApiService::TOKEN_ENDPOINT => Http::response($this->token()),
            GmailApiService::SEND_ENDPOINT => Http::response('', $status)]);
        $this->artisan('gmail:send-test', ['--to' => self::RECIPIENT])->expectsConfirmation(self::PROMPT, 'yes')->assertFailed();
        Http::assertSentCount(2);
    }

    public static function rejections(): array
    {
        return [[401], [403], [429]];
    }

    public function test_ambiguous_send_timeout_is_not_retried_or_reported_delivered(): void
    {
        Http::fake([GmailApiService::TOKEN_ENDPOINT => Http::response($this->token()),
            GmailApiService::SEND_ENDPOINT => Http::failedConnection('synthetic-access must not be displayed')]);
        $this->artisan('gmail:send-test', ['--to' => self::RECIPIENT])->expectsConfirmation(self::PROMPT, 'yes')
            ->expectsOutput('Gmail send outcome is uncertain. No retry was made. Check the sender mailbox before considering another test.')
            ->doesntExpectOutput('synthetic-access')->assertFailed();
        Http::assertSentCount(2);
    }

    public function test_confirmation_declined_and_noninteractive_execution_never_send(): void
    {
        $this->artisan('gmail:send-test', ['--to' => self::RECIPIENT])->expectsConfirmation(self::PROMPT, 'no')->assertFailed();
        $this->artisan('gmail:send-test', ['--to' => self::RECIPIENT, '--no-interaction' => true])->assertFailed();
        Http::assertNothingSent();
    }

    #[DataProvider('environments')]
    public function test_command_is_restricted_to_local_development(string $environment): void
    {
        app()->detectEnvironment(fn () => $environment);
        $this->artisan('gmail:send-test', ['--to' => self::RECIPIENT])->assertFailed();
        Http::assertNothingSent();
    }

    public static function environments(): array
    {
        return [['production'], ['testing'], ['staging']];
    }
}
