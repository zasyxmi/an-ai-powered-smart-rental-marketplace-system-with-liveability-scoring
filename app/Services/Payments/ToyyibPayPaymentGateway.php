<?php

namespace App\Services\Payments;

use App\Contracts\Payments\PaymentGatewayInterface;
use App\Exceptions\PaymentTransactionException;
use App\Models\PaymentTransaction;
use App\Models\User;
use App\Services\ApiUsageAttempt;
use App\Services\ApiUsageRecorder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use JsonException;

class ToyyibPayPaymentGateway implements PaymentGatewayInterface
{
    private const ORIGIN = 'https://dev.toyyibpay.com';

    public function __construct(private ToyyibPaySplitPolicy $splits) {}

    public function provider(): string
    {
        return 'toyyibpay';
    }

    public function validateConfiguration(): PaymentConnectionResult
    {
        $error = $this->configurationError();

        return new PaymentConnectionResult(configurationValid: $error === null, error: $error);
    }

    public function checkConnection(): PaymentConnectionResult
    {
        $configuration = $this->validateConfiguration();
        if (! $configuration->configurationValid) {
            return $configuration;
        }

        return ApiUsageRecorder::observe('category_lookup', function (ApiUsageAttempt $attempt): PaymentConnectionResult {
            $started = hrtime(true);
            try {
                $response = $attempt->send(fn () => Http::asForm()->acceptJson()
                    ->connectTimeout((int) config('payment.toyyibpay.connect_timeout'))
                    ->timeout((int) config('payment.toyyibpay.timeout'))
                    ->withOptions(['verify' => true, 'allow_redirects' => false])
                    ->post(self::ORIGIN.'/index.php/api/getCategoryDetails', [
                        'userSecretKey' => config('payment.toyyibpay.secret_key'),
                        'categoryCode' => config('payment.toyyibpay.category_code'),
                    ]));
            } catch (ConnectionException $exception) {
                $timeout = str_contains(strtolower($exception->getMessage()), 'timed out') || str_contains($exception->getMessage(), 'cURL error 28');

                return $this->failed($timeout ? 'timeout' : 'connection_failure', $started);
            }
            if (! $response->successful()) {
                $error = match (true) {
                    $response->redirect() => 'redirect_rejected',
                    $response->status() === 401 => 'authentication_failure',
                    $response->status() === 403 => 'permission_failure',
                    $response->status() === 429 => 'rate_limited',
                    in_array($response->status(), [408, 504], true) => 'timeout',
                    $response->serverError() => 'provider_error',
                    default => 'http_failure',
                };

                return $this->failed($error, $started);
            }
            if (strlen($response->body()) > 65536) {
                return $this->failed('unexpected_response', $started);
            }
            try {
                $data = json_decode($response->body(), true, 16, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return $this->failed('invalid_json', $started);
            }
            if ($data === []) {
                return $this->failed('empty_category_result', $started);
            }
            if (is_array($data) && in_array($data['status'] ?? null, ['error', 'failed'], true)) {
                return $this->failed('category_verification_failed', $started);
            }
            if (! is_array($data) || (array_is_list($data) && (count($data) !== 1 || ! is_array($data[0])))) {
                return $this->unexpectedCategory($data, $started);
            }
            $category = array_is_list($data) ? $data[0] : $data;
            if ((isset($category['categoryName']) && (! is_string($category['categoryName']) || trim($category['categoryName']) === ''))
                || ! is_string($category['categoryDescription'] ?? null)
                || (! is_string($category['categoryStatus'] ?? null) && ! is_int($category['categoryStatus'] ?? null))) {
                return $this->unexpectedCategory($data, $started);
            }
            $status = (string) $category['categoryStatus'];
            $name = isset($category['categoryName']) ? trim($category['categoryName']) : null;
            if ($name !== null && (mb_strlen($name) > 120 || preg_match('/\A[\p{L}\p{N} ._()\-]+\z/u', $name) !== 1
                || str_contains($name, config('payment.toyyibpay.secret_key')) || str_contains($name, config('payment.toyyibpay.category_code')))) {
                $name = null;
            }
            $recognized = $status === '1';

            return new PaymentConnectionResult(
                configurationValid: true, connectionSuccessful: true, categoryRetrieved: true,
                categoryName: $name, categoryStatus: preg_match('/\A[0-9]{1,3}\z/', $status) ? $status : null,
                durationMs: $this->duration($started), error: $recognized ? null : 'unrecognized_category_status',
            );
        });
    }

    public function validateCheckout(User $payer): void
    {
        $configuration = $this->validateConfiguration();
        if (! $configuration->configurationValid) {
            throw new PaymentTransactionException($configuration->error ?? 'invalid_configuration');
        }
        if (! is_string($payer->name) || trim($payer->name) === '' || mb_strlen($payer->name) > 255 || preg_match('/[\x00-\x1F\x7F]/', $payer->name)
            || ! filter_var($payer->email, FILTER_VALIDATE_EMAIL)
            || ! is_string($payer->phone) || ! preg_match('/\A\+?[0-9 ()-]{8,24}\z/', $payer->phone)
            || ! preg_match('/\A[0-9]{8,15}\z/', preg_replace('/[^0-9]/', '', $payer->phone))) {
            throw new PaymentTransactionException('payer_profile_incomplete');
        }
        $this->returnUrl();
        $callback = config('payment.toyyibpay.callback_url');
        if ($callback !== null && $callback !== '' && (! is_string($callback) || ! $this->validApplicationUrl($callback, false)
            || parse_url($callback, PHP_URL_PATH) !== '/payments/toyyibpay/callback')) {
            throw new PaymentTransactionException('invalid_callback_url');
        }
    }

    public function createBill(PaymentTransaction $transaction): string
    {
        $payer = $transaction->payer;
        $this->validateCheckout($payer);
        if ($transaction->provider !== 'toyyibpay' || $transaction->environment !== 'sandbox' || $transaction->currency !== 'MYR' || $transaction->amount_minor < 1) {
            throw new PaymentTransactionException('invalid_attempt');
        }
        $period = $transaction->rentalBill->period_start->format('M Y');
        $fields = [
            'userSecretKey' => config('payment.toyyibpay.secret_key'), 'categoryCode' => config('payment.toyyibpay.category_code'),
            'billName' => 'Rental '.$period, 'billDescription' => 'Monthly Rental Payment '.$period,
            'billPriceSetting' => 1, 'billPayorInfo' => 1, 'billAmount' => $transaction->amount_minor,
            'billReturnUrl' => $this->returnUrl(), 'billExternalReferenceNo' => $transaction->transaction_reference,
            'billTo' => $payer->name, 'billEmail' => $payer->email, 'billPhone' => preg_replace('/[^0-9]/', '', $payer->phone),
            'billSplitPayment' => 0, 'billPaymentChannel' => 0,
        ];
        if (config('payment.toyyibpay.callback_url')) {
            $fields['billCallbackUrl'] = config('payment.toyyibpay.callback_url');
        }
        $fields = array_replace($fields, $this->splits->requestFields($transaction->allocation_snapshot, $transaction->amount_minor, $fields['billPriceSetting'], $fields['billPaymentChannel']));

        return ApiUsageRecorder::observe('create_bill', function (ApiUsageAttempt $attempt) use ($fields): string {
            try {
                $response = $attempt->send(fn () => Http::asForm()->acceptJson()->connectTimeout((int) config('payment.toyyibpay.connect_timeout'))
                    ->timeout((int) config('payment.toyyibpay.timeout'))->withOptions(['verify' => true, 'allow_redirects' => false])
                    ->post(self::ORIGIN.'/index.php/api/createBill', $fields));
            } catch (ConnectionException) {
                throw new PaymentTransactionException('provider_outcome_uncertain');
            }
            if (! $response->successful() || strlen($response->body()) > 65536) {
                throw new PaymentTransactionException('provider_outcome_uncertain');
            }
            try {
                $data = json_decode($response->body(), true, 16, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new PaymentTransactionException('provider_outcome_uncertain');
            }
            $attempt->responseIssue = (isset($data['error']) || in_array($data['status'] ?? null, ['error', 'failed'], true)) ? 'provider_rejection' : null;
            if (! is_array($data) || ! array_is_list($data) || count($data) !== 1 || ! is_array($data[0]) || ! is_string($data[0]['BillCode'] ?? null)) {
                throw new PaymentTransactionException('provider_outcome_uncertain');
            }
            $this->checkoutUrl($data[0]['BillCode']);

            return $data[0]['BillCode'];
        });
    }

    public function checkoutUrl(string $billCode): string
    {
        if (preg_match('/\A[a-zA-Z0-9]{1,128}\z/', $billCode) !== 1) {
            throw new PaymentTransactionException('unsafe_provider_bill_code');
        }

        return self::ORIGIN.'/'.$billCode;
    }

    public function getBillTransactions(PaymentTransaction $transaction): array
    {
        $configuration = $this->validateConfiguration();
        if (! $configuration->configurationValid) {
            throw new PaymentTransactionException($configuration->error ?? 'invalid_configuration');
        }
        if ($transaction->provider !== 'toyyibpay' || $transaction->environment !== 'sandbox' || $transaction->currency !== 'MYR' || $transaction->provider_bill_code === null) {
            throw new PaymentTransactionException('invalid_verification_target');
        }
        $this->checkoutUrl($transaction->provider_bill_code);

        return ApiUsageRecorder::observe('verify_bill', function (ApiUsageAttempt $attempt) use ($transaction): array {
            try {
                $response = $attempt->send(fn () => Http::asForm()->acceptJson()->connectTimeout((int) config('payment.toyyibpay.connect_timeout'))
                    ->timeout((int) config('payment.toyyibpay.timeout'))->withOptions(['verify' => true, 'allow_redirects' => false])
                    ->post(self::ORIGIN.'/index.php/api/getBillTransactions', ['billCode' => $transaction->provider_bill_code, 'userSecretKey' => config('payment.toyyibpay.secret_key')]));
            } catch (ConnectionException) {
                throw new PaymentTransactionException('verification_unavailable');
            }
            if (! $response->successful() || strlen($response->body()) > 1000000) {
                throw new PaymentTransactionException('verification_unavailable');
            }
            try {
                $data = json_decode($response->body(), true, 32, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new PaymentTransactionException('invalid_verification_response');
            }
            $attempt->responseIssue = (isset($data['error']) || in_array($data['status'] ?? null, ['error', 'failed'], true)) ? 'provider_rejection' : null;
            if (! is_array($data) || ! array_is_list($data) || count($data) > 200 || array_filter($data, static fn ($row): bool => ! is_array($row)) !== []) {
                throw new PaymentTransactionException('invalid_verification_response');
            }

            return $data;
        });
    }

    private function returnUrl(): string
    {
        $base = config('app.url');
        if (! is_string($base) || ! $this->validApplicationUrl($base, true)) {
            throw new PaymentTransactionException('invalid_return_url');
        }

        return rtrim($base, '/').route('tenant.payments.return', [], false);
    }

    private function validApplicationUrl(string $url, bool $localAllowed): bool
    {
        $parts = parse_url($url);
        if (! filter_var($url, FILTER_VALIDATE_URL) || ! is_array($parts) || array_intersect(array_keys($parts), ['user', 'pass', 'query', 'fragment']) !== []) {
            return false;
        }
        $host = strtolower($parts['host'] ?? '');
        $ip = trim($host, '[]');
        $privateIp = filter_var($ip, FILTER_VALIDATE_IP) && ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        $local = in_array($host, ['localhost', '127.0.0.1', '[::1]'], true) || str_ends_with($host, '.test') || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || $privateIp;

        return ($parts['scheme'] ?? '') === 'https' && ($localAllowed || ! $local)
            || $localAllowed && $local && ($parts['scheme'] ?? '') === 'http';
    }

    private function configurationError(): ?string
    {
        if (config('payment.enabled') !== true) {
            return 'disabled';
        }
        if (config('payment.provider') !== 'toyyibpay') {
            return 'unsupported_provider';
        }
        if (config('payment.mode') !== 'sandbox') {
            return 'sandbox_required';
        }
        if (! is_string(config('payment.currency')) || strtoupper(config('payment.currency')) !== 'MYR') {
            return 'unsupported_currency';
        }
        if (config('payment.auto_deduction_enabled') !== false || ! is_bool(config('payment.split_enabled'))) {
            return 'unsupported_payment_features';
        }
        $url = config('payment.toyyibpay.base_url');
        $parts = is_string($url) ? parse_url($url) : false;
        if (! is_array($parts) || ($parts['scheme'] ?? null) !== 'https' || ($parts['host'] ?? null) !== 'dev.toyyibpay.com'
            || array_diff(array_keys($parts), ['scheme', 'host', 'path']) !== [] || ! in_array($parts['path'] ?? '', ['', '/'], true)
            || trim($url) !== $url) {
            return 'invalid_sandbox_origin';
        }
        foreach (['secret_key' => 'missing_secret_key', 'category_code' => 'missing_category_code'] as $field => $missing) {
            $value = config('payment.toyyibpay.'.$field);
            if (! is_string($value) || trim($value) === '') {
                return $missing;
            }
            if (strlen($value) > 1024 || preg_match('/[\s\x00-\x1F\x7F]/', $value)) {
                return 'invalid_credentials_format';
            }
        }
        $timeout = filter_var(config('payment.toyyibpay.timeout'), FILTER_VALIDATE_INT);
        $connect = filter_var(config('payment.toyyibpay.connect_timeout'), FILTER_VALIDATE_INT);
        if ($timeout === false || $connect === false || $timeout < 1 || $timeout > 60 || $connect < 1 || $connect > $timeout) {
            return 'invalid_timeout';
        }

        return null;
    }

    private function failed(string $error, int $started): PaymentConnectionResult
    {
        return new PaymentConnectionResult(configurationValid: true, durationMs: $this->duration($started), error: $error);
    }

    /** Reveal only structure and documented field types, never provider values or arbitrary keys. */
    private function unexpectedCategory(mixed $data, int $started): PaymentConnectionResult
    {
        $list = is_array($data) && array_is_list($data);
        $category = $list ? ($data[0] ?? null) : $data;
        $structure = ['top_level' => is_array($data) ? ($list ? 'list' : 'object') : get_debug_type($data)];
        if ($list) {
            $structure['item_count'] = count($data);
        }
        foreach (['categoryName', 'categoryDescription', 'categoryStatus'] as $field) {
            $structure[$field] = is_array($category) && array_key_exists($field, $category) ? get_debug_type($category[$field]) : 'missing';
        }

        return new PaymentConnectionResult(configurationValid: true, durationMs: $this->duration($started), error: 'unexpected_category_response', responseStructure: $structure);
    }

    private function duration(int $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}
