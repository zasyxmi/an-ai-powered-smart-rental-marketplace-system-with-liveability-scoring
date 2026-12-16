<?php

namespace App\Console\Commands;

use App\Contracts\Payments\PaymentGatewayInterface;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('payment:test')]
#[Description('Verify ToyyibPay Sandbox category connectivity with one read-only request (local only)')]
class TestPaymentConnection extends Command
{
    public function handle(PaymentGatewayInterface $gateway): int
    {
        if (! app()->environment('local')) {
            $this->error('payment:test is restricted to local development. No request was sent.');

            return self::FAILURE;
        }
        $configuration = $gateway->validateConfiguration();
        $this->line('Payment configuration valid: '.($configuration->configurationValid ? 'yes' : 'no'));
        if (! $configuration->configurationValid) {
            $this->error('Configuration rejected ['.$configuration->error.']. No request was sent.');

            return self::FAILURE;
        }
        $this->line('Provider: '.$gateway->provider());
        $this->line('Environment: sandbox');
        $this->line('Currency: MYR');
        $this->line('Sandbox hostname: dev.toyyibpay.com');
        $this->line('Required credentials configured (values hidden).');
        $result = $gateway->checkConnection();
        $this->line('Category information retrieved: '.($result->categoryRetrieved ? 'yes' : 'no'));
        $this->line('Category name: '.($result->categoryName ?? 'Not displayed'));
        $this->line('Category status: '.($result->categoryStatus ?? 'Not supplied'));
        if ($result->responseStructure !== []) {
            $this->line('Response structure (types only): '.json_encode($result->responseStructure));
        }
        $this->line('Response duration: '.($result->durationMs ?? 0).' ms');
        $this->line('Category active/readiness: unverified; status semantics require provider confirmation.');
        $this->line('No payment bills were created. No payment operations were performed.');
        if (! $result->connectionSuccessful || $result->error !== null) {
            $this->error('Category verification unsuccessful ['.($result->error ?? 'unverified_response').']. No retry was made.');

            return self::FAILURE;
        }
        $this->info('Read-only Sandbox connection successful; category information retrieved. Payment capabilities are not verified.');

        return self::SUCCESS;
    }
}
