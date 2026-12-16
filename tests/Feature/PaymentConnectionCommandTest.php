<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PaymentConnectionCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['payment' => ['enabled' => true, 'provider' => 'toyyibpay', 'mode' => 'sandbox', 'currency' => 'myr', 'auto_deduction_enabled' => false, 'split_enabled' => false,
            'toyyibpay' => ['base_url' => 'https://dev.toyyibpay.com', 'secret_key' => 'fake-command-secret', 'category_code' => 'fake-command-category', 'timeout' => 30, 'connect_timeout' => 10]]]);
    }

    public function test_local_diagnostic_retrieves_one_category_with_safe_output(): void
    {
        $this->app['env'] = 'local';
        Http::fake(['https://dev.toyyibpay.com/index.php/api/getCategoryDetails' => Http::response([['categoryName' => 'Synthetic Rental', 'categoryDescription' => 'Test', 'categoryStatus' => '1']])]);
        $this->assertSame(0, Artisan::call('payment:test'));
        $output = Artisan::output();
        foreach (['Provider: toyyibpay', 'Environment: sandbox', 'Currency: MYR', 'dev.toyyibpay.com', 'Category information retrieved: yes', 'Synthetic Rental', 'Category status: 1', 'Response duration:', 'readiness: unverified', 'No payment bills were created'] as $text) {
            $this->assertStringContainsString($text, $output);
        }
        $this->assertStringNotContainsString('fake-command-secret', $output);
        $this->assertStringNotContainsString('fake-command-category', $output);
        Http::assertSentCount(1);
    }

    #[DataProvider('invalidConfiguration')]
    public function test_configuration_failure_sends_no_request(string $field, mixed $value): void
    {
        $this->app['env'] = 'local';
        config(['payment.'.$field => $value]);
        $this->assertSame(1, Artisan::call('payment:test'));
        $this->assertStringContainsString('Configuration rejected', Artisan::output());
        $this->assertStringNotContainsString('fake-command-secret', Artisan::output());
        Http::assertNothingSent();
    }

    public static function invalidConfiguration(): array
    {
        return [['enabled', false], ['toyyibpay.secret_key', null], ['toyyibpay.category_code', ''], ['toyyibpay.base_url', 'https://toyyibpay.com']];
    }

    #[DataProvider('restrictedEnvironments')]
    public function test_non_local_diagnostic_cannot_contact_provider(string $environment): void
    {
        $this->app['env'] = $environment;
        $this->assertSame(1, Artisan::call('payment:test'));
        Http::assertNothingSent();
    }

    public static function restrictedEnvironments(): array
    {
        return [['production'], ['staging'], ['testing']];
    }

    public function test_failed_diagnostic_omits_raw_error_payload_and_does_not_retry(): void
    {
        $this->app['env'] = 'local';
        Http::fake(['https://dev.toyyibpay.com/index.php/api/getCategoryDetails' => Http::response('private fake-command-secret fake-command-category', 403)]);
        $this->assertSame(1, Artisan::call('payment:test'));
        $output = Artisan::output();
        $this->assertStringContainsString('permission_failure', $output);
        $this->assertStringNotContainsString('fake-command-secret', $output);
        $this->assertStringNotContainsString('fake-command-category', $output);
        Http::assertSentCount(1);
    }

    public function test_default_configuration_file_has_empty_placeholders_and_only_sandbox_defaults(): void
    {
        $this->assertFileExists(base_path('config/payment.php'));
        $example = file_get_contents(base_path('.env.example'));
        $this->assertStringContainsString("TOYYIBPAY_SECRET_KEY=\n", str_replace("\r\n", "\n", $example));
        $this->assertStringContainsString('TOYYIBPAY_BASE_URL=https://dev.toyyibpay.com', $example);
        Http::assertNothingSent();
    }

    public function test_unexpected_response_diagnostic_displays_only_documented_field_types(): void
    {
        $this->app['env'] = 'local';
        Http::fake(['https://dev.toyyibpay.com/index.php/api/getCategoryDetails' => Http::response(['categoryName' => 'fake-command-secret', 'unexpected-private-key' => 'private-value'])]);
        $this->assertSame(1, Artisan::call('payment:test'));
        $output = Artisan::output();
        $this->assertStringContainsString('"top_level":"object"', $output);
        $this->assertStringContainsString('"categoryName":"string"', $output);
        foreach (['fake-command-secret', 'unexpected-private-key', 'private-value'] as $secret) {
            $this->assertStringNotContainsString($secret, $output);
        }
        Http::assertSentCount(1);
    }

    public function test_observed_sandbox_object_without_name_passes_read_only_diagnostic(): void
    {
        $this->app['env'] = 'local';
        Http::fake(['https://dev.toyyibpay.com/index.php/api/getCategoryDetails' => Http::response(['categoryDescription' => 'Synthetic description', 'categoryStatus' => '1'])]);
        $this->assertSame(0, Artisan::call('payment:test'));
        $output = Artisan::output();
        $this->assertStringContainsString('Category information retrieved: yes', $output);
        $this->assertStringContainsString('Category name: Not displayed', $output);
        $this->assertStringContainsString('Category status: 1', $output);
        Http::assertSentCount(1);
    }
}
