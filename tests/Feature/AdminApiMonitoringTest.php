<?php

namespace Tests\Feature;

use App\Exceptions\LLMException;
use App\Http\Middleware\EnsureCurrentAccountSession;
use App\Models\ApiUsageLog;
use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\RentalPaymentSchedule;
use App\Models\User;
use App\Services\AI\GoogleMapsGroundingService;
use App\Services\AI\LLMService;
use App\Services\AI\PropertyRetrievalService;
use App\Services\ApiUsageRecorder;
use App\Services\GmailApiService;
use App\Services\GooglePlacesService;
use App\Services\Payments\ToyyibPayPaymentGateway;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AdminApiMonitoringTest extends TestCase
{
    private const DEEPSEEK = 'https://api.deepseek.com/chat/completions';

    protected function setUp(): void
    {
        parent::setUp();
        (require database_path('migrations/2026_12_15_000001_create_api_usage_logs_table.php'))->up();
    }

    public function test_admin_authorization_precedes_reads_and_pages_are_read_only(): void
    {
        Http::fake([]);
        $this->record('chat_completion', 'success', now()->subMinute()->toImmutable(), 17, 40);
        $id = ApiUsageLog::query()->sole()->id;
        $urls = [route('admin.api-monitoring.index'), route('admin.api-monitoring.logs'), route('admin.api-monitoring.show', $id)];
        foreach ($urls as $url) {
            $this->get($url)->assertRedirect(route('admin.login'));
        }
        foreach (['tenant', 'landlord'] as $role) {
            $this->signIn($role);
            foreach ($urls as $url) {
                $this->get($url)->assertForbidden();
            }
        }
        $this->signIn();
        $this->get($urls[0])->assertOk()->assertSee('Provider activity')->assertSee('100.0%');
        $this->get($urls[1])->assertOk()->assertSee('Structured RAG')->assertSee('40 ms');
        $this->get(route('admin.api-monitoring.logs', ['record_id' => $id]))->assertOk()
            ->assertViewHas('records', fn ($records): bool => $records->total() === 1);
        $this->get(route('admin.api-monitoring.logs', ['record_id' => $id + 1]))->assertOk()->assertSee('No activity recorded');
        $this->get($urls[2])->assertOk()->assertSee('Total tokens')->assertSee('deepseek-flash');
        $this->get('/admin/api-monitoring/logs/999999')->assertNotFound();
        $this->post($urls[0])->assertStatus(405);
        $this->assertDatabaseCount('api_usage_logs', 1);
        Http::assertNothingSent();
    }

    public function test_period_and_log_filters_are_validated_and_preserved_for_pagination(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-15 12:30', 'Asia/Kuala_Lumpur'));
        $this->signIn();
        Http::fake([]);
        $this->record('chat_completion', 'success', CarbonImmutable::parse('2026-12-14 15:59:59 UTC'), 1000, 1000);
        foreach (range(1, 11) as $index) {
            $this->record('chat_completion', 'success', CarbonImmutable::parse('2026-12-14 16:00:00 UTC'), $index, $index);
        }
        $this->record('grounded_search', 'timeout', CarbonImmutable::now(), 300, 300);
        $this->record('payment_callback', 'callback_acknowledged', CarbonImmutable::now());
        $this->get(route('admin.api-monitoring.index', ['period' => 'today']))->assertOk()->assertSee('91.7%');
        $this->get(route('admin.api-monitoring.index', ['period' => 'today', 'section' => 'ai']))->assertOk()->assertSee('11 of 11');
        $filters = ['period' => 'custom', 'from' => '2026-12-15', 'to' => '2026-12-15', 'provider' => 'deepseek', 'sort' => 'longest', 'per_page' => 10, 'http_status' => 200];
        $this->get(route('admin.api-monitoring.logs', $filters))->assertOk()
            ->assertViewHas('records', fn ($records): bool => $records->total() === 11 && $records->first()->duration_ms === 11)
            ->assertSee('provider=deepseek');
        $this->get(route('admin.api-monitoring.logs', $filters + ['page' => 2]))->assertOk()
            ->assertViewHas('records', fn ($records): bool => $records->first()->duration_ms === 1);
        $this->get(route('admin.api-monitoring.logs', ['section' => 'errors', 'period' => 'today']))->assertOk()
            ->assertViewHas('records', fn ($records): bool => $records->total() === 1 && $records->first()->outcome === 'timeout');
        $this->getJson(route('admin.api-monitoring.logs', ['min_ms' => 50, 'max_ms' => 20]))->assertUnprocessable();
        $this->getJson(route('admin.api-monitoring.logs', ['sort' => 'arbitrary query']))->assertUnprocessable();
        $this->assertDatabaseCount('api_usage_logs', 14);
        Http::assertNothingSent();
    }

    public function test_deepseek_records_one_attempt_per_send_and_never_persists_private_content(): void
    {
        $this->deepSeekConfig();
        $at = CarbonImmutable::parse('2026-12-15 00:00:00 UTC');
        $this->travelTo($at);
        Http::fake([self::DEEPSEEK => Http::sequence()
            ->push($this->answer() + ['usage' => ['prompt_tokens' => 12, 'completion_tokens' => 5, 'total_tokens' => 17]])
            ->push($this->answer())
            ->push(['error' => 'Private provider message'], 200)
            ->push(['choices' => [['message' => ['role' => 'assistant', 'content' => 'Private incomplete output'], 'finish_reason' => 'length']],
                'usage' => ['total_tokens' => 17]])
            ->push([], 429)
            ->pushFailedConnection('cURL error 28: Private diagnostic')]);
        $this->assertSame('Private answer', $this->ask()['text']);
        $this->ask();
        foreach (['unexpected_response', 'output_truncated', 'rate_limited'] as $expected) {
            try {
                $this->ask();
                $this->fail('Expected a classified DeepSeek failure.');
            } catch (LLMException $failure) {
                $this->assertSame($expected, $failure->classification);
            }
        }
        Http::assertSentCount(5);
        $rows = ApiUsageLog::query()->orderBy('id')->get();
        $this->assertSame(['success', 'success', 'provider_rejection', 'invalid_response', 'rate_limited'], $rows->pluck('outcome')->all());
        $this->assertSame([17, null, null, 17, null], $rows->pluck('total_tokens')->all());
        $this->assertSame($at->getTimestamp(), $rows[0]->requested_at->getTimestamp());
        $this->assertGreaterThanOrEqual(0, $rows[0]->duration_ms);
        foreach (['Private', 'synthetic-llm-key', 'request-trace'] as $value) {
            $this->assertStringNotContainsString($value, $rows->toJson());
        }

        try {
            $this->ask();
            $this->fail('Expected a DeepSeek timeout.');
        } catch (LLMException $failure) {
            $this->assertSame('timeout', $failure->classification);
        }
        $this->assertDatabaseHas('api_usage_logs', ['provider' => 'deepseek', 'outcome' => 'timeout', 'http_status' => null]);
    }

    public function test_integrations_keep_distinct_operations_and_sanitized_metadata(): void
    {
        config([
            'google-maps.server_key' => 'synthetic-places-key',
            'google-maps-grounding.api_key' => 'synthetic-grounding-key',
            'google-maps-grounding.enabled' => true,
            'gmail' => ['enabled' => true, 'sender_email' => 'sender@example.test', 'client_id' => 'synthetic-client',
                'client_secret' => 'synthetic-secret', 'refresh_token' => 'synthetic-refresh', 'timeout' => 15],
            'payment' => ['enabled' => true, 'provider' => 'toyyibpay', 'mode' => 'sandbox', 'currency' => 'myr', 'auto_deduction_enabled' => false, 'split_enabled' => false,
                'toyyibpay' => ['base_url' => 'https://dev.toyyibpay.com', 'secret_key' => 'synthetic-secret', 'category_code' => 'synthetic-category', 'timeout' => 30, 'connect_timeout' => 10]],
        ]);
        $this->mock(PropertyRetrievalService::class)->shouldReceive('locationForGrounding')->once()
            ->andReturn(['latitude' => 3.1, 'longitude' => 101.5]);
        Http::fake([
            GooglePlacesService::ENDPOINT => Http::response(['places' => []]),
            'https://mapstools.googleapis.com/v1:searchText' => Http::response(['contentToken' => 'synthetic-grounding-token']),
            GmailApiService::TOKEN_ENDPOINT => Http::response(['access_token' => 'synthetic-access-token', 'token_type' => 'Bearer', 'expires_in' => 3600]),
            GmailApiService::SEND_ENDPOINT => Http::response(['id' => 'synthetic-message-id']),
            'https://dev.toyyibpay.com/index.php/api/getBillTransactions' => Http::response([]),
            'https://dev.toyyibpay.com/index.php/api/createBill' => Http::response([['BillCode' => 'SyntheticBill']]),
        ]);
        app(GoogleMapsGroundingService::class)->search(1, 'healthcare');
        app(GooglePlacesService::class)->searchNearby(new Property(['latitude' => 3.1, 'longitude' => 101.5]), ['healthcare', 'education']);
        app(GmailApiService::class)->sendPasswordRecovery('private@example.test', 'self_service', 'https://example.test/private-reset', 30);
        $gateway = app(ToyyibPayPaymentGateway::class);
        $attempt = (new PaymentTransaction)->forceFill(['provider' => 'toyyibpay', 'environment' => 'sandbox', 'currency' => 'MYR', 'provider_bill_code' => 'SyntheticBill']);
        $attempt->forceFill(['amount_minor' => 10000, 'transaction_reference' => 'synthetic-payment-ref'])
            ->setRelation('payer', User::factory()->make(['name' => 'Private payer', 'email' => 'private@example.test', 'phone' => '0123456789']))
            ->setRelation('rentalBill', (new RentalPaymentSchedule)->forceFill(['period_start' => '2026-12-01']));
        $this->assertSame('SyntheticBill', $gateway->createBill($attempt));
        $this->assertSame([], $gateway->getBillTransactions($attempt));
        $this->postJson('/payments/toyyibpay/callback', ['hash' => 'synthetic-callback-hash'])->assertStatus(415);
        Http::assertSentCount(7);
        $rows = ApiUsageLog::query()->orderBy('id')->get();
        $this->assertSame(['grounded_search', 'nearby_search', 'nearby_search', 'oauth_refresh', 'send_password_recovery', 'create_bill', 'verify_bill', 'payment_callback'], $rows->pluck('operation')->all());
        $this->assertSame(['success', 'success', 'success', 'success', 'success', 'success', 'success', 'callback_rejected'], $rows->pluck('outcome')->all());
        $this->assertSame([null, null, null, null, null, 'sandbox', 'sandbox', 'sandbox'], $rows->pluck('environment')->all());
        $this->assertSame([null, null, null, null, null, null, null, null], $rows->pluck('total_tokens')->all());
        foreach (['private@example.test', 'private-reset', 'synthetic-', 'SyntheticBill'] as $value) {
            $this->assertStringNotContainsString($value, $rows->toJson());
        }
    }

    public function test_telemetry_write_failures_do_not_break_a_successful_operation(): void
    {
        $this->deepSeekConfig();
        DB::unprepared("CREATE TRIGGER fail_telemetry BEFORE INSERT ON api_usage_logs BEGIN SELECT RAISE(ABORT, 'Private storage failure'); END");
        Log::spy();
        Http::fake([self::DEEPSEEK => Http::response($this->answer())]);
        $this->assertSame('Private answer', $this->ask()['text']);
        $this->assertDatabaseCount('api_usage_logs', 0);
        Log::shouldHaveReceived('warning')->once()->with('API usage telemetry could not be stored.');
        Http::assertSentCount(1);
    }

    public function test_missing_monitoring_table_has_a_graceful_ui_and_preserves_provider_calls(): void
    {
        Schema::rename('api_usage_logs', 'unavailable_api_usage_logs');
        $this->signIn();
        $this->get(route('admin.api-monitoring.index'))->assertOk()->assertSee('Monitoring storage is unavailable');
        $this->get(route('admin.api-monitoring.logs'))->assertOk()->assertSee('Monitoring storage is unavailable');
        $this->get(route('admin.api-monitoring.show', 1))->assertNotFound();
        $this->deepSeekConfig();
        Http::fake([self::DEEPSEEK => Http::response($this->answer())]);
        $this->assertSame('Private answer', $this->ask()['text']);
        Http::assertSentCount(1);
    }

    public function test_telemetry_is_deferred_until_commit_and_discarded_on_rollback(): void
    {
        DB::transaction(function (): void {
            $this->record('verify_bill', 'success', CarbonImmutable::now());
            $this->assertDatabaseCount('api_usage_logs', 0);
        });
        $this->assertDatabaseCount('api_usage_logs', 1);
        DB::beginTransaction();
        $this->record('create_bill', 'success', CarbonImmutable::now());
        DB::rollBack();
        $this->assertDatabaseCount('api_usage_logs', 1);
    }

    private function signIn(string $role = 'admin'): void
    {
        $user = User::factory()->make(['id' => 1, 'role' => $role, 'account_status' => 'active', 'session_epoch' => 0]);
        $this->actingAs($user)->withSession([EnsureCurrentAccountSession::SESSION_KEY => '0']);
    }

    private function record(string $operation, string $outcome, CarbonImmutable $at, ?int $tokens = null, ?int $duration = null): void
    {
        ApiUsageRecorder::record($operation, $outcome, $at, 200, $duration, 'deepseek-flash', ['total_tokens' => $tokens]);
    }

    private function deepSeekConfig(): void
    {
        config(['llm' => ['provider' => 'deepseek', 'api_key' => 'synthetic-llm-key', 'base_url' => 'https://api.deepseek.com',
            'model' => 'deepseek-flash', 'timeout' => 30, 'max_tokens' => 300, 'temperature' => 0.2, 'thinking_enabled' => false]]);
    }

    private function answer(): array
    {
        return ['id' => 'request-trace', 'model' => '<script>Private model</script>',
            'choices' => [['message' => ['role' => 'assistant', 'content' => 'Private answer'], 'finish_reason' => 'stop']]];
    }

    private function ask(): array
    {
        return app(LLMService::class)->chat([['role' => 'user', 'content' => 'Private question']]);
    }
}
