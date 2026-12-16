<?php

namespace Tests\Feature;

use App\Exceptions\GmailApiException;
use App\Services\GmailApiService;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GmailApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['gmail' => ['enabled' => true, 'sender_email' => 'sender@example.test', 'client_id' => 'synthetic-client',
            'client_secret' => 'synthetic-client-secret', 'refresh_token' => 'synthetic-refresh-token', 'timeout' => 20]]);
    }

    private function data(): array
    {
        return ['email' => 'tenant@outside.test', 'tenant_name' => 'Nur Aisyah', 'property_title' => 'Bilik Selesa',
            'stage' => 'due_today', 'message' => 'Your monthly rental payment is due today.', 'pending_verification' => false,
            'period_start' => '2026-11-26', 'period_end' => '2026-12-25', 'currency' => 'MYR', 'amount' => '460.00',
            'due_date' => '2026-11-26', 'url' => 'http://localhost:8000/tenant/tenancies/8/bills/1'];
    }

    private function token(): array
    {
        return ['access_token' => 'synthetic-access-token', 'token_type' => 'Bearer', 'expires_in' => 3600, 'scope' => GmailApiService::SCOPE];
    }

    public function test_refresh_and_gmail_send_use_official_endpoints_and_rfc_base64url_message(): void
    {
        Http::fake([GmailApiService::TOKEN_ENDPOINT => function ($request, $options) {
            $this->assertTrue($options['verify']);
            $this->assertFalse($options['allow_redirects']);

            return Http::response($this->token());
        }, GmailApiService::SEND_ENDPOINT => Http::response(['id' => 'syntheticMessage01'])]);
        $gmail = app(GmailApiService::class);
        $this->assertSame('syntheticMessage01', $gmail->send($this->data(), $gmail->accessToken()));
        Http::assertSent(function ($request) {
            if ($request->url() !== GmailApiService::TOKEN_ENDPOINT) {
                return false;
            }
            $this->assertTrue($request->hasHeader('Content-Type', 'application/x-www-form-urlencoded'));

            return $request->data() === ['client_id' => 'synthetic-client', 'client_secret' => 'synthetic-client-secret',
                'refresh_token' => 'synthetic-refresh-token', 'grant_type' => 'refresh_token'];
        });
        Http::assertSent(function ($request) {
            if ($request->url() !== GmailApiService::SEND_ENDPOINT) {
                return false;
            }
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer synthetic-access-token'));
            $this->assertSame(['raw'], array_keys($request->data()));
            $this->assertMatchesRegularExpression('/\A[A-Za-z0-9_-]+\z/', $request['raw']);
            $mime = base64_decode(strtr($request['raw'], '-_', '+/'));
            $this->assertStringContainsString('From: sender@example.test', $mime);
            $this->assertStringContainsString('To: tenant@outside.test', $mime);
            $this->assertStringContainsString('Your Monthly Rental Payment Is Due Today', $mime);
            $this->assertStringContainsString('multipart/alternative', $mime);
            $decoded = quoted_printable_decode($mime);
            foreach (['460.00', '2026-11-26', '2026-12-25', 'Bilik Selesa', 'No automatic bank deduction'] as $value) {
                $this->assertStringContainsString($value, $decoded);
            }
            foreach (['synthetic-refresh-token', 'synthetic-client-secret', 'synthetic-access-token'] as $secret) {
                $this->assertStringNotContainsString($secret, $mime);
            }

            return true;
        });
        Http::assertSentCount(2);
    }

    #[DataProvider('missingConfig')]
    public function test_disabled_or_incomplete_configuration_never_calls_google(string $key, mixed $value): void
    {
        config(['gmail.'.$key => $value]);
        try {
            app(GmailApiService::class)->accessToken();
            $this->fail('Invalid Gmail configuration accepted.');
        } catch (GmailApiException $e) {
            $this->assertSame('gmail_configuration_unavailable', $e->classification);
        }
        Http::assertNothingSent();
    }

    public static function missingConfig(): array
    {
        return [['enabled', false], ['client_id', null], ['client_secret', ''], ['refresh_token', null], ['timeout', 21], ['sender_email', "sender@example.test\r\nBcc:x@y.test"]];
    }

    #[DataProvider('tokenFailures')]
    public function test_token_failures_are_safe_and_do_not_attempt_email(mixed $response, int $status, string $classification, bool $retryable): void
    {
        Http::fake([GmailApiService::TOKEN_ENDPOINT => Http::response($response, $status)]);
        try {
            app(GmailApiService::class)->accessToken();
            $this->fail('Token failure accepted.');
        } catch (GmailApiException $e) {
            $this->assertSame($classification, $e->classification);
            $this->assertSame($retryable, $e->retryable);
            $this->assertStringNotContainsString('synthetic-client-secret', $e->getMessage());
        }
        Http::assertSentCount(1);
    }

    public static function tokenFailures(): array
    {
        return [[['error' => 'invalid_grant'], 400, 'oauth_invalid_grant', false], [['error' => 'invalid_client'], 401, 'oauth_invalid_client', false],
            ['', 403, 'oauth_request_rejected', false], ['', 429, 'oauth_request_rejected', true], ['', 500, 'oauth_request_rejected', true],
            ['bad json', 200, 'oauth_invalid_response', false], [[], 200, 'oauth_invalid_response', false],
            [['access_token' => 'x', 'token_type' => ['bad'], 'expires_in' => 3600], 200, 'oauth_invalid_response', false],
            [['access_token' => 'x', 'token_type' => 'Bearer', 'expires_in' => 3600, 'scope' => 'https://mail.google.com/'], 200, 'oauth_scope_mismatch', false]];
    }

    #[DataProvider('sendFailures')]
    public function test_send_rejections_and_ambiguous_results_do_not_retry_automatically(mixed $body, int $status, string $classification, bool $uncertain, bool $retryable): void
    {
        Http::fake([GmailApiService::SEND_ENDPOINT => Http::response($body, $status)]);
        try {
            app(GmailApiService::class)->send($this->data(), 'synthetic-access-token');
            $this->fail('Failure treated as accepted.');
        } catch (GmailApiException $e) {
            $this->assertSame($classification, $e->classification);
            $this->assertSame($uncertain, $e->uncertain);
            $this->assertSame($retryable, $e->retryable);
        }
        Http::assertSentCount(1);
    }

    public static function sendFailures(): array
    {
        return [['', 401, 'gmail_authentication_rejected', false, false], ['', 403, 'gmail_permission_rejected', false, false],
            ['', 429, 'gmail_rate_limited', false, true], ['', 500, 'gmail_send_uncertain', true, false],
            ['', 408, 'gmail_send_uncertain', true, false], ['', 302, 'gmail_send_uncertain', true, false],
            ['not json', 200, 'gmail_send_uncertain', true, false], [[], 200, 'gmail_send_uncertain', true, false],
            [['error' => ['errors' => [['reason' => 'userRateLimitExceeded']]]], 403, 'gmail_rate_limited', false, true]];
    }

    public function test_token_connection_failure_is_retryable_but_send_timeout_is_uncertain(): void
    {
        Http::fake([GmailApiService::TOKEN_ENDPOINT => Http::failedConnection('Synthetic timeout containing synthetic-refresh-token')]);
        try {
            app(GmailApiService::class)->accessToken();
            $this->fail('Timeout accepted.');
        } catch (GmailApiException $e) {
            $this->assertTrue($e->retryable);
            $this->assertFalse($e->uncertain);
            $this->assertStringNotContainsString('synthetic-refresh-token', $e->getMessage());
        }
        Http::fake([GmailApiService::SEND_ENDPOINT => Http::failedConnection('Synthetic timeout')]);
        try {
            app(GmailApiService::class)->send($this->data(), 'synthetic-access-token');
            $this->fail('Timeout accepted.');
        } catch (GmailApiException $e) {
            $this->assertTrue($e->uncertain);
            $this->assertFalse($e->retryable);
        }
    }

    public function test_untrusted_content_stays_in_utf8_email_body_and_cannot_inject_headers_or_html(): void
    {
        $data = $this->data();
        $data['property_title'] = "<script>alert(1)</script>\r\nBcc: attacker@example.test";
        $data['tenant_name'] = 'Aisyah & 学生';
        $mime = base64_decode(strtr(app(GmailApiService::class)->rawMessage($data), '-_', '+/'));
        $headers = explode("\r\n\r\n", $mime, 2)[0];
        $this->assertStringNotContainsString('Bcc:', $headers);
        $decoded = quoted_printable_decode($mime);
        $this->assertStringContainsString('&lt;script&gt;', $decoded);
        $this->assertStringContainsString('学生', $decoded);
        $data['email'] = "valid@example.test\r\nBcc:attacker@example.test";
        $this->expectException(GmailApiException::class);
        app(GmailApiService::class)->rawMessage($data);
    }

    public function test_readiness_command_is_local_and_offline_and_hides_credentials(): void
    {
        $this->artisan('gmail:check')->assertFailed();
        app()->detectEnvironment(fn () => 'local');
        $this->artisan('gmail:check')->expectsOutput('Configuration ready: yes')->doesntExpectOutput('synthetic-client-secret')->doesntExpectOutput('synthetic-refresh-token')->assertSuccessful();
        Http::assertNothingSent();
    }
}
