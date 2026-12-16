<?php

namespace Tests\Feature;

use App\Contracts\Payments\PaymentGatewayInterface;
use App\Services\Payments\ToyyibPayPaymentGateway;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ToyyibPayPaymentGatewayTest extends TestCase
{
    private const ENDPOINT = 'https://dev.toyyibpay.com/index.php/api/getCategoryDetails';

    protected function setUp(): void
    {
        parent::setUp();
        config(['payment' => ['enabled' => true, 'provider' => 'toyyibpay', 'mode' => 'sandbox', 'currency' => 'myr', 'auto_deduction_enabled' => false, 'split_enabled' => false,
            'toyyibpay' => ['base_url' => 'https://dev.toyyibpay.com', 'secret_key' => 'synthetic-secret', 'category_code' => 'synthetic-category', 'timeout' => 30, 'connect_timeout' => 10]]]);
        Http::preventStrayRequests();
    }

    #[DataProvider('invalidConfigurations')]
    public function test_invalid_configuration_never_sends_credentials(string $path, mixed $value, string $error): void
    {
        config(['payment.'.$path => $value]);
        $result = app(PaymentGatewayInterface::class)->checkConnection();
        $this->assertFalse($result->configurationValid);
        $this->assertSame($error, $result->error);
        Http::assertNothingSent();
    }

    public static function invalidConfigurations(): array
    {
        $cases = [
            ['enabled', false, 'disabled'], ['provider', 'stripe', 'unsupported_provider'],
            ['mode', 'production', 'sandbox_required'], ['currency', 'usd', 'unsupported_currency'],
            ['toyyibpay.secret_key', '', 'missing_secret_key'], ['toyyibpay.category_code', null, 'missing_category_code'],
            ['toyyibpay.secret_key', "bad\nsecret", 'invalid_credentials_format'],
            ['toyyibpay.timeout', 0, 'invalid_timeout'], ['toyyibpay.timeout', 61, 'invalid_timeout'],
            ['toyyibpay.connect_timeout', 31, 'invalid_timeout'], ['toyyibpay.timeout', 1.5, 'invalid_timeout'],
            ['auto_deduction_enabled', true, 'unsupported_payment_features'], ['split_enabled', 'unsafe', 'unsupported_payment_features'],
        ];
        foreach (['https://toyyibpay.com', 'http://dev.toyyibpay.com', 'https://dev.toyyibpay.com.evil.test', 'https://evil.test/dev.toyyibpay.com',
            'https://dev.toyyibpay.com:443', 'https://user:pass@dev.toyyibpay.com', 'https://dev.toyyibpay.com/api',
            'https://dev.toyyibpay.com?test=1', 'https://dev.toyyibpay.com#test', '//dev.toyyibpay.com', ' https://dev.toyyibpay.com',
            'https://dev.toyyibpay.com.', 'https://dev.toyyibpay.com%2fevil.test', 'https://dev.toyyibpay.com?'] as $url) {
            $cases[] = ['toyyibpay.base_url', $url, 'invalid_sandbox_origin'];
        }

        return $cases;
    }

    #[DataProvider('documentedStatuses')]
    public function test_category_lookup_uses_exact_secure_form_request_and_keeps_readiness_unverified(string|int $status): void
    {
        Log::spy();
        Http::fake(function (Request $request, array $options) use ($status) {
            $this->assertFalse($options['allow_redirects']);
            $this->assertTrue($options['verify']);
            $this->assertSame(30, $options['timeout']);
            $this->assertSame(10, $options['connect_timeout']);

            return Http::response([['categoryName' => 'Synthetic Rental', 'categoryDescription' => 'Test only', 'categoryStatus' => $status, 'ignored' => 'private-provider-field']]);
        });
        $gateway = app(PaymentGatewayInterface::class);
        $this->assertInstanceOf(ToyyibPayPaymentGateway::class, $gateway);
        $this->assertSame('toyyibpay', $gateway->provider());
        $result = $gateway->checkConnection();
        $this->assertTrue($result->connectionSuccessful);
        $this->assertTrue($result->categoryRetrieved);
        $this->assertSame('1', $result->categoryStatus);
        $this->assertNull($result->error);
        $this->assertFalse($result->toArray()['category_readiness_verified']);
        $this->assertSame('Synthetic Rental', $result->categoryName);
        $serialized = json_encode($result->toArray());
        foreach (['synthetic-secret', 'synthetic-category', 'private-provider-field', 'categoryDescription'] as $secret) {
            $this->assertStringNotContainsString($secret, $serialized);
        }
        Http::assertSent(fn (Request $request) => $request->url() === self::ENDPOINT && $request->method() === 'POST'
            && $request->hasHeader('Content-Type', 'application/x-www-form-urlencoded') && ! $request->hasHeader('Authorization')
            && $request->data() === ['userSecretKey' => 'synthetic-secret', 'categoryCode' => 'synthetic-category']);
        Http::assertSentCount(1);
        Log::shouldNotHaveReceived('error');
        Log::shouldNotHaveReceived('info');
        Log::shouldNotHaveReceived('debug');
    }

    public static function documentedStatuses(): array
    {
        return [['1'], [1]];
    }

    #[DataProvider('sandboxObjects')]
    public function test_sandbox_object_responses_allow_missing_name_without_inventing_it(array $category, ?string $name): void
    {
        Http::fake([self::ENDPOINT => Http::response($category)]);
        $result = app(PaymentGatewayInterface::class)->checkConnection();
        $this->assertTrue($result->categoryRetrieved);
        $this->assertTrue($result->connectionSuccessful);
        $this->assertNull($result->error);
        $this->assertSame($name, $result->categoryName);
        $this->assertSame('1', $result->categoryStatus);
        $this->assertFalse($result->toArray()['category_readiness_verified']);
        Http::assertSentCount(1);
    }

    public static function sandboxObjects(): array
    {
        return [
            [['categoryDescription' => 'Synthetic description', 'categoryStatus' => '1'], null],
            [['categoryName' => 'Synthetic Rental', 'categoryDescription' => '', 'categoryStatus' => 1], 'Synthetic Rental'],
        ];
    }

    #[DataProvider('failedResponses')]
    public function test_bad_provider_responses_are_safe_without_retries(mixed $body, int $httpStatus, string $error): void
    {
        Http::fake([self::ENDPOINT => Http::response($body, $httpStatus, ['Location' => 'https://evil.test/steal'])]);
        $result = app(PaymentGatewayInterface::class)->checkConnection();
        $this->assertSame($error, $result->error);
        $this->assertStringNotContainsString('synthetic-secret', json_encode($result->toArray()));
        Http::assertSentCount(1);
    }

    public static function failedResponses(): array
    {
        $category = ['categoryName' => 'Synthetic', 'categoryDescription' => 'Test', 'categoryStatus' => '0'];

        return [
            [[], 200, 'empty_category_result'], ['<html>synthetic-secret</html>', 200, 'invalid_json'],
            [['status' => 'error', 'msg' => 'synthetic-secret'], 200, 'category_verification_failed'],
            [['success' => true], 200, 'unexpected_category_response'], [[['categoryName' => 'Bad']], 200, 'unexpected_category_response'],
            [['categoryDescription' => 'Test', 'categoryStatus' => '0'], 200, 'unrecognized_category_status'],
            [['categoryDescription' => 'Test'], 200, 'unexpected_category_response'],
            [['categoryName' => [], 'categoryDescription' => 'Test', 'categoryStatus' => '1'], 200, 'unexpected_category_response'],
            [[$category], 200, 'unrecognized_category_status'], [[true], 200, 'unexpected_category_response'],
            ['null', 200, 'unexpected_category_response'], [[$category, $category], 200, 'unexpected_category_response'],
            ['synthetic-secret', 401, 'authentication_failure'], ['', 403, 'permission_failure'], ['', 429, 'rate_limited'],
            ['', 500, 'provider_error'], ['', 504, 'timeout'], ['', 400, 'http_failure'], ['', 302, 'redirect_rejected'],
            [str_repeat('x', 65537), 200, 'unexpected_response'],
        ];
    }

    #[DataProvider('connectionFailures')]
    public function test_connection_failures_do_not_leak_exception_messages(string $message, string $error): void
    {
        Http::fake([self::ENDPOINT => Http::failedConnection($message.' synthetic-secret')]);
        $result = app(PaymentGatewayInterface::class)->checkConnection();
        $this->assertSame($error, $result->error);
        $this->assertStringNotContainsString('synthetic-secret', json_encode($result->toArray()));
        Http::assertSentCount(1);
    }

    public static function connectionFailures(): array
    {
        return [['Could not connect', 'connection_failure'], ['cURL error 28: timed out', 'timeout']];
    }

    public function test_provider_reflected_credentials_and_terminal_markup_are_not_exposed_as_category_names(): void
    {
        Http::fake([self::ENDPOINT => Http::response([['categoryName' => '<info>synthetic-secret</info>', 'categoryDescription' => '', 'categoryStatus' => '1']])]);
        $this->assertNull(app(PaymentGatewayInterface::class)->checkConnection()->categoryName);
        Http::assertSentCount(1);
    }
}
