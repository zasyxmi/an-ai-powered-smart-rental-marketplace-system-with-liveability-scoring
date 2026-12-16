<?php

namespace App\Console\Commands;

use App\Models\PaymentTransaction;
use App\Services\Payments\PaymentVerificationService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('payment:verify {payment_transaction_id} {--apply : Apply independently verified provider evidence after confirmation}')]
#[Description('Local Sandbox verification: one read-only provider lookup; database changes require --apply and confirmation')]
class VerifyPayment extends Command
{
    public function handle(PaymentVerificationService $verification): int
    {
        if (! app()->environment('local')) {
            $this->error('This diagnostic is restricted to local development. No request sent.');

            return self::FAILURE;
        }
        $id = filter_var($this->argument('payment_transaction_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false || ! PaymentTransaction::whereKey($id)->exists()) {
            $this->error('Payment attempt is unavailable.');

            return self::FAILURE;
        }
        $apply = (bool) $this->option('apply');
        if ($apply && ! $this->confirm('Apply independently verified Sandbox evidence to local financial records?', false)) {
            $this->line('Cancelled. No request or financial change made.');

            return self::FAILURE;
        }
        try {
            $result = $verification->verify($id, $apply);
        } catch (\Throwable) {
            $this->error('Verification unavailable. No unverified payment was credited.');

            return self::FAILURE;
        }
        $this->line('Provider: toyyibpay | Environment: sandbox');
        $this->line('Mode: '.($apply ? 'apply' : 'read-only'));
        $this->line('Result: '.$result['status']);
        $this->line('Reason: '.($result['reason'] ?? 'none'));
        $this->line('Normalized evidence count: '.$result['evidence_count']);
        $this->line('No provider bills created; no receipts generated.');

        return in_array($result['status'], ['verified', 'already_verified', 'pending', 'unconfirmed'], true) ? self::SUCCESS : self::FAILURE;
    }
}
