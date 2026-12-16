<?php

namespace App\Services\Payments;

final readonly class PaymentConnectionResult
{
    public function __construct(
        public bool $configurationValid,
        public bool $connectionSuccessful = false,
        public bool $categoryRetrieved = false,
        public ?string $categoryName = null,
        public ?string $categoryStatus = null,
        public ?int $durationMs = null,
        public ?string $error = null,
        public array $responseStructure = [],
    ) {}

    /** @return array{provider: string, environment: ?string, currency: ?string, configuration_valid: bool, connection_successful: bool, category_retrieved: bool, category_name: ?string, category_status: ?string, category_readiness_verified: bool, duration_ms: ?int, error: ?string} */
    public function toArray(): array
    {
        return [
            'provider' => 'toyyibpay', 'environment' => $this->configurationValid ? 'sandbox' : null, 'currency' => $this->configurationValid ? 'MYR' : null,
            'configuration_valid' => $this->configurationValid, 'connection_successful' => $this->connectionSuccessful,
            'category_retrieved' => $this->categoryRetrieved, 'category_name' => $this->categoryName,
            'category_status' => $this->categoryStatus, 'category_readiness_verified' => false,
            'duration_ms' => $this->durationMs, 'error' => $this->error,
        ];
    }
}
