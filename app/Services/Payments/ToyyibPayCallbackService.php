<?php

namespace App\Services\Payments;

use App\Contracts\Payments\PaymentGatewayInterface;
use App\Exceptions\PaymentTransactionException;
use App\Models\PaymentTransaction;
use Closure;
use Illuminate\Support\Facades\Validator;

class ToyyibPayCallbackService
{
    public function __construct(private PaymentGatewayInterface $gateway, private PaymentVerificationService $verification, private MoneyConverter $money) {}

    /** @param array<string, mixed> $payload */
    public function handle(array $payload, ?Closure $onStage = null): string
    {
        $validator = Validator::make($payload, [
            'order_id' => ['required', 'string', 'size:26', 'regex:/\A[0-9A-HJKMNP-TV-Z]{26}\z/'],
            'refno' => ['required', 'string', 'max:191', 'regex:/\A[^\x00-\x1F\x7F]+\z/u'],
            'status' => ['required', 'string', 'in:1,2,3'], 'billcode' => ['required', 'string', 'regex:/\A[A-Za-z0-9]{1,128}\z/'],
            'amount' => ['required', 'string', 'max:32'], 'hash' => ['required', 'string', 'regex:/\A[a-fA-F0-9]{32}\z/'],
            'reason' => ['nullable', 'string', 'max:512'], 'transaction_time' => ['nullable', 'string', 'max:64'],
        ]);
        if ($validator->fails()) {
            throw new PaymentTransactionException('invalid_callback');
        }
        $data = $validator->validated();
        if (! in_array($data['status'], ['1', '2', '3'], true)) {
            throw new PaymentTransactionException('invalid_callback');
        }
        try {
            $this->money->toMinor($data['amount']);
        } catch (\InvalidArgumentException) {
            throw new PaymentTransactionException('invalid_callback');
        }
        if (! $this->gateway->validateConfiguration()->configurationValid) {
            throw new PaymentTransactionException('callback_unavailable');
        }
        $expected = md5(config('payment.toyyibpay.secret_key').$data['status'].$data['order_id'].$data['refno'].'ok');
        $onStage?->__invoke('hash_check');
        if (! hash_equals($expected, strtolower($data['hash']))) {
            throw new PaymentTransactionException('invalid_callback_hash');
        }
        $onStage?->__invoke('hash_validated');
        $attempt = PaymentTransaction::where('transaction_reference', $data['order_id'])->where('provider', 'toyyibpay')->where('environment', 'sandbox')->first();
        if (! $attempt) {
            throw new PaymentTransactionException('unknown_callback');
        }
        $onStage?->__invoke('transaction_found');
        if ($attempt->provider_bill_code === null || ! hash_equals($attempt->provider_bill_code, $data['billcode'])) {
            throw new PaymentTransactionException('callback_bill_mismatch');
        }

        $onStage?->__invoke('verification_started');

        return $this->verification->verify($attempt->id, true)['status'];
    }
}
