<?php

namespace App\Contracts\Payments;

use App\Models\PaymentTransaction;
use App\Models\User;
use App\Services\Payments\PaymentConnectionResult;

interface PaymentGatewayInterface
{
    public function provider(): string;

    public function validateConfiguration(): PaymentConnectionResult;

    public function checkConnection(): PaymentConnectionResult;

    public function validateCheckout(User $payer): void;

    public function createBill(PaymentTransaction $transaction): string;

    public function checkoutUrl(string $billCode): string;

    /** @return list<array<string, mixed>> */
    public function getBillTransactions(PaymentTransaction $transaction): array;
}
