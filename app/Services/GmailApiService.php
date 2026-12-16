<?php

namespace App\Services;

use App\Exceptions\GmailApiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Mime\Email;

class GmailApiService
{
    public const SCOPE = 'https://www.googleapis.com/auth/gmail.send';

    public const TOKEN_ENDPOINT = 'https://oauth2.googleapis.com/token';

    public const SEND_ENDPOINT = 'https://gmail.googleapis.com/gmail/v1/users/me/messages/send';

    /** @return array{enabled: bool, ready: bool, issues: list<string>} */
    public function readiness(): array
    {
        $issues = [];
        foreach (['sender_email', 'client_id', 'client_secret', 'refresh_token'] as $key) {
            $value = config('gmail.'.$key);
            if (! is_string($value) || trim($value) === '' || strlen($value) > 8192 || preg_match('/[\r\n\x00]/', $value)) {
                $issues[] = 'missing_or_invalid_'.$key;
            }
        }
        if (! filter_var(config('gmail.sender_email'), FILTER_VALIDATE_EMAIL)) {
            $issues[] = 'invalid_sender_email';
        }
        $timeout = config('gmail.timeout');
        if (filter_var($timeout, FILTER_VALIDATE_INT) === false || $timeout < 1 || $timeout > 20) {
            $issues[] = 'invalid_timeout';
        }

        return ['enabled' => config('gmail.enabled') === true, 'ready' => config('gmail.enabled') === true && $issues === [], 'issues' => $issues];
    }

    private function client(): PendingRequest
    {
        if (! $this->readiness()['ready']) {
            throw new GmailApiException('gmail_configuration_unavailable');
        }
        $timeout = (int) config('gmail.timeout');

        return Http::acceptJson()->timeout($timeout)->connectTimeout(min(5, $timeout))->withOptions(['verify' => true, 'allow_redirects' => false]);
    }

    public function accessToken(): string
    {
        return ApiUsageRecorder::observe('oauth_refresh', function (ApiUsageAttempt $attempt): string {
            try {
                $response = $attempt->send(fn () => $this->client()->asForm()->post(self::TOKEN_ENDPOINT, [
                    'client_id' => config('gmail.client_id'), 'client_secret' => config('gmail.client_secret'),
                    'refresh_token' => config('gmail.refresh_token'), 'grant_type' => 'refresh_token',
                ]));
            } catch (ConnectionException) {
                throw new GmailApiException('oauth_connection_failure', retryable: true);
            }
            if (! $response->successful()) {
                $reason = strlen($response->body()) <= 65536 ? $response->json('error') : null;
                throw new GmailApiException(in_array($reason, ['invalid_grant', 'invalid_client'], true) ? 'oauth_'.$reason : 'oauth_request_rejected',
                    retryable: $response->status() === 429 || $response->serverError());
            }
            $data = strlen($response->body()) <= 65536 ? $response->json() : null;
            $attempt->responseIssue = (isset($data['error'])) ? 'provider_rejection' : null;
            if (! is_array($data) || ! is_string($data['access_token'] ?? null) || strlen($data['access_token']) > 8192
                || $data['access_token'] === '' || preg_match('/[\s\x00-\x1F\x7F]/', $data['access_token'])
                || ! is_string($data['token_type'] ?? null) || strtolower($data['token_type']) !== 'bearer'
                || ! is_int($data['expires_in'] ?? null) || $data['expires_in'] < 60 || $data['expires_in'] > 86400) {
                throw new GmailApiException('oauth_invalid_response');
            }
            if (isset($data['scope']) && (! is_string($data['scope']) || preg_split('/\s+/', trim($data['scope'])) !== [self::SCOPE])) {
                throw new GmailApiException('oauth_scope_mismatch');
            }

            return $data['access_token'];
        });
    }

    /** @param array<string, mixed> $data */
    public function rawMessage(array $data): string
    {
        $sender = config('gmail.sender_email');
        if (! is_string($sender) || ! filter_var($sender, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $sender)
            || ! is_string($data['email'] ?? null) || ! filter_var($data['email'], FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $data['email'])) {
            throw new GmailApiException('invalid_email_address');
        }
        $subject = ($data['pending_verification'] ?? false) ? 'Rental Payment Reminder — Confirmation Pending' : match ($data['stage']) {
            'upcoming_3_days' => 'Rental Payment Reminder — Due in 3 Days',
            'due_today' => 'Your Monthly Rental Payment Is Due Today',
            'overdue_1_day' => 'Rental Payment Reminder — Payment Overdue',
            default => throw new GmailApiException('invalid_reminder_stage'),
        };
        $clean = static fn (string $text): string => preg_replace('/[\x00-\x1F\x7F]/u', ' ', $text);
        $text = 'Hello '.$clean($data['tenant_name']).",\n\n".$data['message']."\nProperty: ".$clean($data['property_title'])
            ."\nRental period: ".$data['period_start'].' to '.$data['period_end']."\nOutstanding amount: ".$data['currency'].' '.$data['amount']
            ."\nDue date: ".$data['due_date']." (Asia/Kuala_Lumpur)\n\nLog in to review your bill and pay manually through ToyyibPay: ".$data['url']
            ."\nIf you have already paid, please check your payment verification status. No automatic bank deduction is performed.\n\nSmart Rental Marketplace";
        $email = (new Email)->from($sender)->to($data['email'])->subject($subject)->text($text, 'utf-8')
            ->html(view('emails.rental-payment-reminder', ['reminder' => $data])->render(), 'utf-8');

        return $this->encodeMessage($email);
    }

    /** Gmail acceptance is not inbox delivery. @param array<string, mixed> $data */
    public function send(array $data, #[\SensitiveParameter] string $accessToken): string
    {
        $this->client();

        return $this->sendRaw($this->rawMessage($data), $accessToken, 'send_payment_reminder');
    }

    /** Manual diagnostic only; no rental data or reminder state is involved. */
    public function sendTest(string $recipient): string
    {
        $this->client();
        if (strlen($recipient) > 254 || ! filter_var($recipient, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $recipient)) {
            throw new GmailApiException('invalid_email_address');
        }
        $email = (new Email)->from(config('gmail.sender_email'))->to($recipient)
            ->subject('[TEST] Smart Rental Gmail API connection test')
            ->text('This is one manually confirmed Gmail API test email from Smart Rental Marketplace. It is not a rental payment reminder. No rental bill, payment, tenancy or automatic reminder setting has been changed.', 'utf-8');

        return $this->sendRaw($this->encodeMessage($email), $this->accessToken(), 'send_test');
    }

    public function sendPasswordRecovery(string $recipient, string $source, #[\SensitiveParameter] ?string $link, int $minutes): void
    {
        $this->client();
        $subject = $link === null ? 'SmartRental password changed' : 'Reset your SmartRental password';
        $message = match ($source) {
            'admin_assisted' => 'A SmartRental administrator requested a password reset for your account.',
            'self_service' => 'A password reset was requested through SmartRental Forgot Password.',
            'completed' => 'Your SmartRental password was changed and your previous sessions were revoked.',
        };
        $guidance = $link === null
            ? 'If you did not make this change, contact SmartRental support.'
            : 'If you did not expect this request, ignore this email or contact SmartRental support.';
        $text = "SmartRental\n\n".$message."\n\n"
            .($link === null ? '' : 'Reset Password: '.$link."\nThis link expires in ".$minutes." minutes.\n\n").$guidance;
        $email = (new Email)->from(config('gmail.sender_email'))->to($recipient)->subject($subject)->text($text, 'utf-8')
            ->html(view('emails.password-recovery', compact('subject', 'message', 'link', 'minutes', 'guidance'))->render(), 'utf-8');

        $this->sendRaw($this->encodeMessage($email), $this->accessToken(), 'send_password_recovery');
    }

    public function sendPropertyModeration(string $recipient, string $message): void
    {
        $this->client();
        $email = (new Email)->from(config('gmail.sender_email'))->to($recipient)
            ->subject('SmartRental listing moderation update')->text($message, 'utf-8');
        $this->sendRaw($this->encodeMessage($email), $this->accessToken(), 'send_property_moderation');
    }

    public function sendTenancyTermination(string $recipient): void
    {
        $this->client();
        $email = (new Email)->from(config('gmail.sender_email'))->to($recipient)
            ->subject('SmartRental tenancy update')->text('There is an update to your tenancy termination. Sign in to SmartRental and open your tenancy to review it.', 'utf-8');
        $this->sendRaw($this->encodeMessage($email), $this->accessToken(), 'send_tenancy_termination');
    }

    private function encodeMessage(Email $email): string
    {
        return rtrim(strtr(base64_encode($email->toString()), '+/', '-_'), '=');
    }

    private function sendRaw(#[\SensitiveParameter] string $raw, #[\SensitiveParameter] string $accessToken, string $operation): string
    {
        $client = $this->client();

        return ApiUsageRecorder::observe($operation, function (ApiUsageAttempt $attempt) use ($client, $accessToken, $raw): string {
            try {
                $response = $attempt->send(fn () => $client->withToken($accessToken)->post(self::SEND_ENDPOINT, ['raw' => $raw]));
            } catch (ConnectionException) {
                throw new GmailApiException('gmail_send_uncertain', uncertain: true);
            }
            if (! $response->successful()) {
                $reasons = strlen($response->body()) <= 65536 ? $response->json('error.errors') : null;
                $rateLimited = $response->status() === 429 || ($response->status() === 403 && is_array($reasons)
                    && collect($reasons)->contains(fn ($error): bool => is_array($error) && in_array($error['reason'] ?? null, ['rateLimitExceeded', 'userRateLimitExceeded'], true)));
                $ambiguous = $response->serverError() || $response->status() === 408 || $response->redirect();
                throw new GmailApiException(match (true) {
                    $rateLimited => 'gmail_rate_limited', $response->status() === 401 => 'gmail_authentication_rejected',
                    $response->status() === 403 => 'gmail_permission_rejected', $ambiguous => 'gmail_send_uncertain',
                    default => 'gmail_request_rejected',
                }, retryable: $rateLimited, uncertain: $ambiguous);
            }
            $id = strlen($response->body()) <= 65536 ? $response->json('id') : null;
            $attempt->responseIssue = (strlen($response->body()) <= 65536 && $response->json('error') !== null) ? 'provider_rejection' : null;
            if (! is_string($id) || ! preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $id)) {
                throw new GmailApiException('gmail_send_uncertain', uncertain: true);
            }

            return $id;
        });
    }
}
