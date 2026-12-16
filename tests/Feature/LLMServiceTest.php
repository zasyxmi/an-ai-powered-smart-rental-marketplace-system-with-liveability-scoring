<?php

namespace Tests\Feature;

use App\Exceptions\LLMException;
use App\Services\AI\LLMService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LLMServiceTest extends TestCase
{
    private const ENDPOINT = 'https://api.deepseek.com/chat/completions';

    private bool $configurationLoaded;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configurationLoaded = config()->has('llm.provider') && config()->has('llm.model') && config()->has('llm.base_url');
        config(['llm' => ['provider' => 'deepseek', 'api_key' => 'dummy-llm-test-key', 'base_url' => 'https://api.deepseek.com', 'model' => 'deepseek-flash', 'timeout' => 30, 'max_tokens' => 300, 'temperature' => 0.2, 'thinking_enabled' => false]]);
        Http::preventStrayRequests();
    }

    private function answer(): array
    {
        return ['id' => 'chat-test-id', 'model' => 'provider-reported-model', 'choices' => [['message' => ['role' => 'assistant', 'content' => 'A helpful answer.', 'reasoning_content' => 'PRIVATE REASONING'], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 12, 'completion_tokens' => 5, 'total_tokens' => 17]];
    }

    public function test_application_loads_the_llm_configuration_namespace(): void
    {
        $this->assertTrue($this->configurationLoaded);
        Http::assertNothingSent();
    }

    private function failure(array $messages = [['role' => 'user', 'content' => 'Harmless question']]): LLMException
    {
        try {
            app(LLMService::class)->chat($messages);
        } catch (LLMException $exception) {
            return $exception;
        }
        $this->fail('Expected a classified LLM error.');
    }

    public function test_sends_bounded_json_chat_with_bearer_key_and_parses_only_safe_result_fields(): void
    {
        $messages = [['role' => 'system', 'content' => 'Answer briefly.'], ['role' => 'user', 'content' => 'Hello'], ['role' => 'assistant', 'content' => 'Hello!'], ['role' => 'user', 'content' => 'Thanks']];
        $options = [];
        Http::fake([self::ENDPOINT => function (Request $request, array $requestOptions) use (&$options) {
            $options = $requestOptions;

            return Http::response($this->answer());
        }]);
        Log::spy();
        $result = app(LLMService::class)->chat($messages);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::ENDPOINT && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer dummy-llm-test-key') && $request->hasHeader('Content-Type', 'application/json')
            && $request->data() === ['model' => 'deepseek-flash', 'messages' => $messages, 'max_tokens' => 300, 'thinking' => ['type' => 'disabled'], 'stream' => false, 'temperature' => 0.2]);
        Http::assertSentCount(1);
        $this->assertSame(30, $options['timeout']);
        $this->assertSame(5, $options['connect_timeout']);
        $this->assertFalse($options['allow_redirects']);
        $this->assertTrue($options['verify']);
        $this->assertSame('A helpful answer.', $result['text']);
        $this->assertSame('deepseek', $result['provider']);
        $this->assertSame('provider-reported-model', $result['model']);
        $this->assertSame('chat-test-id', $result['request_id']);
        $this->assertSame(['input_tokens' => 12, 'output_tokens' => 5, 'total_tokens' => 17], $result['usage']);
        $this->assertSame('stop', $result['finish_reason']);
        $this->assertIsInt($result['duration_ms']);
        $this->assertGreaterThanOrEqual(0, $result['duration_ms']);
        $this->assertStringNotContainsString('PRIVATE REASONING', json_encode($result));
        $this->assertStringNotContainsString('dummy-llm-test-key', json_encode($result));
        foreach (['debug', 'info', 'warning', 'error'] as $level) {
            Log::shouldNotHaveReceived($level);
        }
    }

    public function test_configured_model_tokens_timeout_and_thinking_mode_are_used_without_ineffective_temperature(): void
    {
        config(['llm.model' => 'deepseek-v4-pro', 'llm.max_tokens' => 800, 'llm.timeout' => 12, 'llm.thinking_enabled' => true]);
        Http::fake([self::ENDPOINT => function (Request $request, array $options) {
            $this->assertSame(12, $options['timeout']);

            return Http::response($this->answer());
        }]);
        app(LLMService::class)->chat([['role' => 'user', 'content' => 'Hello']]);
        Http::assertSent(fn (Request $request): bool => $request['model'] === 'deepseek-v4-pro' && $request['max_tokens'] === 800 && $request['thinking'] === ['type' => 'enabled'] && ! array_key_exists('temperature', $request->data()));
        Http::assertSentCount(1);
    }

    public function test_optional_metadata_remains_unknown_instead_of_being_fabricated(): void
    {
        Http::fake([self::ENDPOINT => Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => 'Answer']]]])]);
        $result = app(LLMService::class)->chat([['role' => 'user', 'content' => 'Hello']]);
        $this->assertNull($result['model']);
        $this->assertNull($result['request_id']);
        $this->assertNull($result['finish_reason']);
        $this->assertSame(['input_tokens' => null, 'output_tokens' => null, 'total_tokens' => null], $result['usage']);
        Http::assertSentCount(1);
    }

    public function test_missing_api_key_fails_before_sending_any_request(): void
    {
        config(['llm.api_key' => '']);
        $error = $this->failure();
        $this->assertSame('missing_api_key', $error->classification);
        $this->assertStringContainsString('LLM_API_KEY', $error->getMessage());
        Http::assertNothingSent();
    }

    #[DataProvider('invalidSettings')]
    public function test_invalid_server_configuration_cannot_send_requests(string $setting, mixed $value, string $classification): void
    {
        config(['llm.'.$setting => $value]);
        $this->assertSame($classification, $this->failure()->classification);
        Http::assertNothingSent();
    }

    public static function invalidSettings(): array
    {
        return [
            ['provider', 'other', 'invalid_configuration'], ['model', 'unknown', 'unsupported_model'],
            ['base_url', 'http://api.deepseek.com', 'invalid_configuration'], ['base_url', 'https://evil.example', 'invalid_configuration'],
            ['base_url', 'https://api.deepseek.com@evil.example', 'invalid_configuration'], ['base_url', 'https://api.deepseek.com?url=evil', 'invalid_configuration'],
            ['timeout', 0, 'invalid_configuration'], ['timeout', 61, 'invalid_configuration'], ['timeout', '30oops', 'invalid_configuration'],
            ['max_tokens', 0, 'invalid_configuration'], ['max_tokens', 4097, 'invalid_configuration'], ['max_tokens', 1.5, 'invalid_configuration'],
            ['temperature', -0.1, 'invalid_configuration'], ['temperature', 2.1, 'invalid_configuration'], ['temperature', 'invalid', 'invalid_configuration'],
            ['thinking_enabled', 'not-a-boolean', 'invalid_configuration'], ['api_key', "bad\r\nheader", 'invalid_configuration'],
        ];
    }

    #[DataProvider('invalidMessages')]
    public function test_invalid_roles_content_and_input_size_fail_before_api_calls(array $messages): void
    {
        $this->assertSame('invalid_messages', $this->failure($messages)->classification);
        Http::assertNothingSent();
    }

    public static function invalidMessages(): array
    {
        return [[[]], [[['role' => 'tool', 'content' => 'no tools']]], [[['role' => 'user', 'content' => ' ']]], [[['role' => 'user', 'content' => ['image' => 'no']]]], [[['role' => 'user', 'content' => 'Hello', 'tools' => []]]], [[['role' => 'user', 'content' => str_repeat('a', 8001)]]], [array_fill(0, 21, ['role' => 'user', 'content' => 'Hello'])], [array_fill(0, 5, ['role' => 'user', 'content' => str_repeat('a', 8000)])], [[2 => ['role' => 'user', 'content' => 'Hello']]], [[['role' => 'user', 'content' => "\xFF"]]]];
    }

    #[DataProvider('httpErrors')]
    public function test_provider_http_errors_are_classified_without_leaking_bodies_or_retrying(int $status, string $classification): void
    {
        Log::spy();
        Http::fake([self::ENDPOINT => Http::response(['error' => ['message' => 'SECRET BODY dummy-llm-test-key']], $status)]);
        $error = $this->failure();
        $this->assertSame($classification, $error->classification);
        $this->assertSame($status, $error->httpStatus);
        $this->assertNull($error->getPrevious());
        $this->assertStringNotContainsString('SECRET BODY', $error->getMessage());
        $this->assertStringNotContainsString('dummy-llm-test-key', $error->getMessage());
        report($error);
        Log::shouldNotHaveReceived('error');
        Http::assertSentCount(1);
    }

    public static function httpErrors(): array
    {
        return [[400, 'invalid_request'], [401, 'authentication_failure'], [402, 'insufficient_balance'], [403, 'permission_failure'], [404, 'unsupported_model'], [408, 'timeout'], [422, 'invalid_request'], [429, 'rate_limited'], [500, 'provider_error'], [503, 'provider_error'], [504, 'timeout'], [302, 'unexpected_http_status']];
    }

    #[DataProvider('badResponses')]
    public function test_invalid_empty_truncated_and_tool_responses_are_not_exposed_as_completed_answers(mixed $response, string $classification): void
    {
        Http::fake([self::ENDPOINT => Http::response($response)]);
        $this->assertSame($classification, $this->failure()->classification);
        Http::assertSentCount(1);
    }

    public static function badResponses(): array
    {
        return [
            ['not JSON', 'invalid_json'], ['null', 'unexpected_response'], [[], 'unexpected_response'],
            [['choices' => [['message' => ['role' => 'user', 'content' => 'Wrong role']]]], 'unexpected_response'],
            [['choices' => [['message' => ['role' => 'assistant', 'content' => ['wrong']]]]], 'unexpected_response'],
            [['choices' => [['message' => ['role' => 'assistant', 'content' => '  ']]]], 'empty_response'],
            [['choices' => [['message' => ['role' => 'assistant', 'content' => 'Partial'], 'finish_reason' => 'length']]], 'output_truncated'],
            [['choices' => [['message' => ['role' => 'assistant', 'content' => null, 'reasoning_content' => 'Private'], 'finish_reason' => 'length']]], 'output_truncated'],
            [['choices' => [['message' => ['role' => 'assistant', 'content' => 'Tool', 'tool_calls' => [['name' => 'execute']]]]]], 'unexpected_response'],
            [['choices' => [['message' => ['role' => 'assistant', 'content' => 'Private'], 'finish_reason' => 'content_filter']]], 'unexpected_response'],
        ];
    }

    #[DataProvider('connectionFailures')]
    public function test_network_failure_and_timeout_are_safe_and_never_retried(string $message, string $classification): void
    {
        $attempts = 0;
        Http::fake([self::ENDPOINT => function () use (&$attempts, $message) {
            $attempts++;
            throw new ConnectionException($message.' Authorization: Bearer dummy-llm-test-key');
        }]);
        $error = $this->failure();
        $this->assertSame($classification, $error->classification);
        $this->assertSame(1, $attempts);
        $this->assertNull($error->getPrevious());
        $this->assertStringNotContainsString('dummy-llm-test-key', $error->getMessage());
    }

    public static function connectionFailures(): array
    {
        return [['Could not resolve host', 'connection_failure'], ['cURL error 28: Operation timed out', 'timeout']];
    }

    public function test_compatible_v1_url_and_string_environment_limits_are_supported(): void
    {
        config(['llm.base_url' => 'https://api.deepseek.com/v1/', 'llm.timeout' => '20', 'llm.max_tokens' => '200', 'llm.temperature' => '0.3']);
        Http::fake(['https://api.deepseek.com/v1/chat/completions' => Http::response($this->answer())]);
        app(LLMService::class)->chat([['role' => 'user', 'content' => 'Hello']]);
        Http::assertSent(fn (Request $request): bool => $request['max_tokens'] === 200 && $request['temperature'] === 0.3);
        Http::assertSentCount(1);
    }
}
