<?php

namespace App\Services\AI;

use App\Exceptions\LLMException;
use App\Services\ApiUsageAttempt;
use App\Services\ApiUsageRecorder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use JsonException;

class LLMService
{
    public const MODELS = ['deepseek-flash', 'deepseek-v4-pro'];

    public const MAX_OUTPUT_TOKENS = 4096;

    public const MAX_MESSAGES = 20;

    public const MAX_MESSAGE_BYTES = 8000;

    public const MAX_INPUT_BYTES = 32000;

    /**
     * Accept text-only messages from future prompt orchestration; never retrieve database context here.
     *
     * @param  list<array{role: string, content: string}>  $messages
     * @return array{text: string, provider: string, model: ?string, request_id: ?string, usage: array{input_tokens: ?int, output_tokens: ?int, total_tokens: ?int}, finish_reason: ?string, duration_ms: int}
     */
    public function chat(#[\SensitiveParameter] array $messages): array
    {
        $settings = $this->settings();
        $this->validateMessages($messages);
        $key = config('llm.api_key');
        if (! is_string($key) || trim($key) === '') {
            throw new LLMException('missing_api_key', 'Ask AI is not configured. Set the server-side LLM_API_KEY.');
        }
        if (strlen($key) > 1024 || preg_match('/[\s\x00-\x1F\x7F]/', $key)) {
            throw new LLMException('invalid_configuration', 'The server-side LLM credential configuration is invalid.');
        }

        $payload = [
            'model' => $settings['model'],
            'messages' => $messages,
            'max_tokens' => $settings['max_tokens'],
            'thinking' => ['type' => $settings['thinking_enabled'] ? 'enabled' : 'disabled'],
            'stream' => false,
        ];
        if (! $settings['thinking_enabled']) {
            $payload['temperature'] = $settings['temperature'];
        }

        return ApiUsageRecorder::observe('chat_completion', function (ApiUsageAttempt $attempt) use ($key, $settings, $payload): array {
            $started = hrtime(true);
            try {
                $response = $attempt->send(fn () => Http::asJson()->acceptJson()->withToken($key)
                    ->connectTimeout(min(5, $settings['timeout']))->timeout($settings['timeout'])
                    ->withOptions(['allow_redirects' => false, 'verify' => true])
                    ->post($settings['base_url'].'/chat/completions', $payload));
            } catch (ConnectionException $exception) {
                $timedOut = str_contains(strtolower($exception->getMessage()), 'timed out')
                    || str_contains($exception->getMessage(), 'cURL error 28');
                throw new LLMException($timedOut ? 'timeout' : 'connection_failure', $timedOut
                    ? 'The LLM request timed out. No automatic retry was made.'
                    : 'The LLM provider could not be reached. No automatic retry was made.');
            }
            $duration = (int) round((hrtime(true) - $started) / 1_000_000);
            if (! $response->successful()) {
                [$classification, $message] = match ($response->status()) {
                    400, 422 => ['invalid_request', 'The LLM provider rejected the request parameters.'],
                    401 => ['authentication_failure', 'The LLM provider rejected the server credentials.'],
                    402 => ['insufficient_balance', 'The LLM provider account has insufficient balance.'],
                    403 => ['permission_failure', 'The LLM provider denied access to this request.'],
                    404 => ['unsupported_model', 'The configured model or API resource is unavailable.'],
                    408, 504 => ['timeout', 'The LLM provider request timed out.'],
                    429 => ['rate_limited', 'The LLM provider rate limit was reached. Try again later.'],
                    default => $response->serverError()
                        ? ['provider_error', 'The LLM provider is temporarily unavailable.']
                        : ['unexpected_http_status', 'The LLM provider returned an unexpected HTTP status.'],
                };
                throw new LLMException($classification, $message, $response->status());
            }

            try {
                $data = json_decode($response->body(), true, 64, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new LLMException('invalid_json', 'The LLM provider returned invalid JSON.');
            }
            $attempt->responseIssue = isset($data['error']) ? 'provider_rejection' : null;
            $attempt->tokens = [
                'input_tokens' => $this->optionalTokens($data['usage']['prompt_tokens'] ?? null),
                'output_tokens' => $this->optionalTokens($data['usage']['completion_tokens'] ?? null),
                'total_tokens' => $this->optionalTokens($data['usage']['total_tokens'] ?? null),
            ];
            $choice = is_array($data) ? ($data['choices'][0] ?? null) : null;
            if (! is_array($choice) || ! is_array($choice['message'] ?? null)
                || ($choice['message']['role'] ?? null) !== 'assistant') {
                throw new LLMException('unexpected_response', 'The LLM provider returned an unexpected response structure.');
            }
            $finishReason = $this->optionalString($choice['finish_reason'] ?? null);
            if ($finishReason === 'length') {
                throw new LLMException('output_truncated', 'The LLM response reached its token limit and is incomplete.');
            }
            if (! empty($choice['message']['tool_calls']) || ! empty($choice['message']['server_tool_calls'])
                || ($finishReason !== null && $finishReason !== 'stop')) {
                throw new LLMException('unexpected_response', 'The LLM provider did not return a completed text answer.');
            }
            $text = $choice['message']['content'] ?? null;
            if (! is_string($text)) {
                throw new LLMException('unexpected_response', 'The LLM provider returned an unexpected text response.');
            }
            if (trim($text) === '') {
                throw new LLMException('empty_response', 'The LLM provider returned an empty answer.');
            }

            return [
                'text' => trim($text),
                'provider' => 'deepseek',
                'model' => $this->optionalString($data['model'] ?? null),
                'request_id' => $this->optionalString($data['id'] ?? null),
                'usage' => $attempt->tokens,
                'finish_reason' => $finishReason,
                'duration_ms' => $duration,
            ];
        }, $settings['model']);
    }

    /** @return array{base_url: string, model: string, timeout: int, max_tokens: int, thinking_enabled: bool, temperature: float} */
    private function settings(): array
    {
        if (config('llm.provider') !== 'deepseek') {
            throw new LLMException('invalid_configuration', 'Only the DeepSeek LLM provider is supported.');
        }
        $baseUrl = config('llm.base_url');
        if (! is_string($baseUrl) || ! in_array(rtrim($baseUrl, '/'), ['https://api.deepseek.com', 'https://api.deepseek.com/v1'], true)) {
            throw new LLMException('invalid_configuration', 'Configure an approved HTTPS DeepSeek base URL.');
        }
        $model = config('llm.model');
        if (! in_array($model, self::MODELS, true)) {
            throw new LLMException('unsupported_model', 'Configure a supported DeepSeek model: deepseek-flash or deepseek-v4-pro.');
        }
        $timeout = filter_var(config('llm.timeout'), FILTER_VALIDATE_INT);
        $maxTokens = filter_var(config('llm.max_tokens'), FILTER_VALIDATE_INT);
        $temperature = config('llm.temperature');
        $thinking = config('llm.thinking_enabled');
        if ($timeout === false || $timeout < 1 || $timeout > 60
            || $maxTokens === false || $maxTokens < 1 || $maxTokens > self::MAX_OUTPUT_TOKENS
            || ! is_numeric($temperature) || ! is_finite((float) $temperature) || $temperature < 0 || $temperature > 2
            || ! is_bool($thinking)) {
            throw new LLMException('invalid_configuration', 'LLM limits are invalid: timeout 1-60 seconds, output 1-4096 tokens, temperature 0-2, and boolean thinking mode required.');
        }

        return ['base_url' => rtrim($baseUrl, '/'), 'model' => $model, 'timeout' => $timeout, 'max_tokens' => $maxTokens, 'thinking_enabled' => $thinking, 'temperature' => (float) $temperature];
    }

    /** @param list<array{role: string, content: string}> $messages */
    private function validateMessages(array $messages): void
    {
        if (! array_is_list($messages) || count($messages) < 1 || count($messages) > self::MAX_MESSAGES) {
            throw new LLMException('invalid_messages', 'Provide between 1 and 20 text chat messages.');
        }
        $bytes = 0;
        foreach ($messages as $message) {
            if (! is_array($message) || array_diff(array_keys($message), ['role', 'content']) !== []
                || ! in_array($message['role'] ?? null, ['system', 'user', 'assistant'], true)
                || ! is_string($message['content'] ?? null) || trim($message['content']) === ''
                || ! mb_check_encoding($message['content'], 'UTF-8') || strlen($message['content']) > self::MAX_MESSAGE_BYTES) {
                throw new LLMException('invalid_messages', 'Messages must contain only an allowed role and non-empty UTF-8 text of at most 8000 bytes.');
            }
            $bytes += strlen($message['content']);
        }
        if ($bytes > self::MAX_INPUT_BYTES) {
            throw new LLMException('invalid_messages', 'The combined chat input must not exceed 32000 bytes.');
        }
    }

    private function optionalString(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    private function optionalTokens(mixed $value): ?int
    {
        return is_int($value) && $value >= 0 ? $value : null;
    }
}
