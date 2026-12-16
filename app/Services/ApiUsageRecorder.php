<?php

namespace App\Services;

use App\Exceptions\GmailApiException;
use App\Exceptions\GroundingException;
use App\Exceptions\LLMException;
use App\Exceptions\PaymentTransactionException;
use App\Services\AI\LLMService;
use App\Services\Payments\PaymentConnectionResult;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class ApiUsageRecorder
{
    public const OPERATIONS = [
        'chat_completion' => ['deepseek', 'Structured RAG · chat completion'],
        'grounded_search' => ['google_grounding', 'Grounded place search'],
        'nearby_search' => ['google_places', 'Nearby facility search'],
        'create_bill' => ['toyyibpay', 'Create Sandbox bill'],
        'verify_bill' => ['toyyibpay', 'Look up Sandbox transactions'],
        'category_lookup' => ['toyyibpay', 'Look up Sandbox category'],
        'payment_callback' => ['toyyibpay', 'Incoming Sandbox callback'],
        'oauth_refresh' => ['gmail', 'OAuth token refresh'],
        'send_payment_reminder' => ['gmail', 'Send payment reminder'],
        'send_password_recovery' => ['gmail', 'Send password recovery message'],
        'send_property_moderation' => ['gmail', 'Send property moderation message'],
        'send_tenancy_termination' => ['gmail', 'Send tenancy termination update'],
        'send_test' => ['gmail', 'Send test message'],
    ];

    public const PROVIDERS = [
        'deepseek' => 'DeepSeek', 'google_grounding' => 'Google Maps Grounding',
        'google_places' => 'Google Places', 'toyyibpay' => 'ToyyibPay', 'gmail' => 'Gmail API',
    ];

    public const AI_OPERATIONS = ['chat_completion', 'grounded_search'];

    public const OUTCOMES = [
        'success', 'http_failure', 'provider_rejection', 'rate_limited', 'timeout',
        'connection_failure', 'invalid_response', 'partial_response', 'authentication_failure',
        'permission_failure', 'unknown', 'callback_acknowledged', 'callback_rejected',
    ];

    /**
     * @template T
     *
     * @param  Closure(ApiUsageAttempt): T  $perform
     * @return T
     */
    public static function observe(string $operation, Closure $perform, ?string $model = null): mixed
    {
        $attempt = new ApiUsageAttempt;
        $classification = null;
        $result = null;
        $completed = false;

        try {
            $result = $perform($attempt);
            $completed = true;

            return $result;
        } catch (LLMException|GroundingException|GmailApiException|PaymentTransactionException $failure) {
            $classification = $failure->classification;

            throw $failure;
        } finally {
            if ($attempt->requestedAt !== null) {
                $classification = $attempt->responseIssue ?? $classification ?? ($result instanceof PaymentConnectionResult ? $result->error : null);
                $outcome = $attempt->connectionFailure
                    ?? self::classify($attempt->status, $completed && $classification === null,
                        $classification);
                self::record($operation, $outcome, $attempt->requestedAt, $attempt->status, $attempt->duration,
                    $model, $attempt->tokens);
            }
        }
    }

    public static function classify(?int $status, bool $accepted, ?string $classification = null): string
    {
        return match (true) {
            $status === 429 || in_array($classification, ['rate_limited', 'gmail_rate_limited'], true) => 'rate_limited',
            in_array($status, [408, 504], true) || $classification === 'timeout' => 'timeout',
            $status === 401 || in_array($classification, ['authentication_failure', 'oauth_invalid_client', 'oauth_invalid_grant'], true) => 'authentication_failure',
            $status === 403 || in_array($classification, ['permission_failure', 'oauth_scope_mismatch'], true) => 'permission_failure',
            $status === null => 'unknown',
            $status >= 300 || $status < 200 => 'http_failure',
            $accepted => 'success',
            $classification === 'partial_response' => 'partial_response',
            in_array($classification, ['provider_rejection', 'category_verification_failed', 'empty_category_result', 'unrecognized_category_status'], true) => 'provider_rejection',
            default => 'invalid_response',
        };
    }

    /** @param array<string, mixed> $usage */
    public static function record(string $operation, string $outcome, CarbonImmutable $requestedAt, ?int $status, ?int $duration, ?string $model = null, array $usage = []): void
    {
        if (! isset(self::OPERATIONS[$operation]) || ! in_array($outcome, self::OUTCOMES, true)) {
            return;
        }

        $provider = self::OPERATIONS[$operation][0];
        $attributes = [
            'provider' => $provider,
            'operation' => $operation,
            'outcome' => $outcome,
            'http_status' => $status !== null && $status >= 100 && $status <= 599 ? $status : null,
            'duration_ms' => self::counter($duration),
            'model' => $provider === 'deepseek' && in_array($model, LLMService::MODELS, true) ? $model : null,
            'input_tokens' => $provider === 'deepseek' ? self::counter($usage['input_tokens'] ?? null) : null,
            'output_tokens' => $provider === 'deepseek' ? self::counter($usage['output_tokens'] ?? null) : null,
            'total_tokens' => $provider === 'deepseek' ? self::counter($usage['total_tokens'] ?? null) : null,
            'environment' => $provider === 'toyyibpay' ? 'sandbox' : null,
            'requested_at' => $requestedAt->utc()->toDateTimeString(),
            'created_at' => CarbonImmutable::now('UTC')->toDateTimeString(),
        ];

        try {
            $connection = DB::connection();
            $write = static function () use ($connection, $attributes): void {
                try {
                    $connection->table('api_usage_logs')->insert($attributes);
                } catch (Throwable) {
                    try {
                        if (! $connection->getSchemaBuilder()->hasTable('api_usage_logs')) {
                            return;
                        }
                    } catch (Throwable) {
                        // Diagnose storage outages without including exception details.
                    }
                    self::diagnostic();
                }
            };
            if ($connection->transactionLevel() > 0) {
                $connection->afterCommit($write);
            } else {
                $write();
            }
        } catch (Throwable) {
            self::diagnostic();
        }
    }

    private static function counter(mixed $value): ?int
    {
        return is_int($value) && $value >= 0 && $value <= 4_294_967_295 ? $value : null;
    }

    private static function diagnostic(): void
    {
        try {
            Log::warning('API usage telemetry could not be stored.');
        } catch (Throwable) {
            // An unavailable diagnostic sink cannot affect the integration.
        }
    }
}
