<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AIConnectionCommandTest extends TestCase
{
    private const ENDPOINT = 'https://api.deepseek.com/chat/completions';

    protected function setUp(): void
    {
        parent::setUp();
        config(['llm' => ['provider' => 'deepseek', 'api_key' => 'dummy-command-key', 'base_url' => 'https://api.deepseek.com', 'model' => 'deepseek-flash', 'timeout' => 30, 'max_tokens' => 300, 'temperature' => 0.2, 'thinking_enabled' => false]]);
        Http::preventStrayRequests();
    }

    public function test_local_connection_command_sends_one_harmless_fake_request_and_displays_safe_metadata(): void
    {
        $this->app['env'] = 'local';
        Http::fake([self::ENDPOINT => Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => 'ASK AI CONNECTION SUCCESSFUL'], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 9, 'completion_tokens' => 6, 'total_tokens' => 15]])]);
        $this->assertSame(0, Artisan::call('ai:test'));
        $output = Artisan::output();
        foreach (['LLM provider: deepseek', 'Configured model: deepseek-flash', 'Connection successful', 'AI response: ASK AI CONNECTION SUCCESSFUL', 'Response duration:', 'input_tokens: 9', 'output_tokens: 6', 'total_tokens: 15'] as $text) {
            $this->assertStringContainsString($text, $output);
        }
        $this->assertStringNotContainsString('dummy-command-key', $output);
        Http::assertSent(fn ($request): bool => $request['messages'] === [['role' => 'user', 'content' => 'Reply with exactly: ASK AI CONNECTION SUCCESSFUL']]);
        Http::assertSentCount(1);
    }

    public function test_local_connection_failure_returns_failure_exit_code_without_credentials_or_provider_body(): void
    {
        $this->app['env'] = 'local';
        Http::fake([self::ENDPOINT => Http::response(['error' => 'SECRET RESPONSE dummy-command-key'], 402)]);
        $this->assertSame(1, Artisan::call('ai:test'));
        $output = Artisan::output();
        $this->assertStringContainsString('Connection failed [insufficient_balance]', $output);
        $this->assertStringNotContainsString('dummy-command-key', $output);
        $this->assertStringNotContainsString('SECRET RESPONSE', $output);
        $this->assertStringNotContainsString('Stack trace', $output);
        Http::assertSentCount(1);
    }

    public function test_local_missing_configuration_does_not_send_request(): void
    {
        $this->app['env'] = 'local';
        config(['llm.api_key' => null]);
        $this->assertSame(1, Artisan::call('ai:test'));
        $this->assertStringContainsString('missing_api_key', Artisan::output());
        Http::assertNothingSent();
    }

    #[DataProvider('restrictedEnvironments')]
    public function test_command_is_blocked_outside_local_environment(string $environment): void
    {
        $this->app['env'] = $environment;
        $this->assertSame(1, Artisan::call('ai:test'));
        $this->assertStringContainsString('restricted to the local development environment', Artisan::output());
        Http::assertNothingSent();
    }

    public static function restrictedEnvironments(): array
    {
        return [['production'], ['staging'], ['testing']];
    }

    public function test_unexpected_diagnostic_content_is_not_printed_or_retried_and_missing_usage_is_unknown(): void
    {
        $this->app['env'] = 'local';
        Http::fake([self::ENDPOINT => Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => 'Unexpected dummy-command-key PRIVATE BODY']]]])]);
        $this->assertSame(1, Artisan::call('ai:test'));
        $output = Artisan::output();
        $this->assertStringContainsString('unexpected diagnostic answer', $output);
        $this->assertStringContainsString('total_tokens: Not supplied', $output);
        $this->assertStringNotContainsString('dummy-command-key', $output);
        $this->assertStringNotContainsString('PRIVATE BODY', $output);
        Http::assertSentCount(1);
    }
}
