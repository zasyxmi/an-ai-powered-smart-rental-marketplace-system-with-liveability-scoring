<?php

namespace App\Jobs;

use App\Models\PaymentReminderDelivery;
use App\Services\PaymentReminderService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendRentalPaymentReminder implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(public int $deliveryId) {}

    public function handle(PaymentReminderService $reminders): void
    {
        if ($reminders->deliver($this->deliveryId) === 'retryable') {
            $this->release($this->attempts() <= 1 ? 60 : 300);
        }
    }

    public function failed(?\Throwable $exception): void
    {
        $delivery = PaymentReminderDelivery::find($this->deliveryId);
        if ($delivery && in_array($delivery->status, ['processing', 'retryable'], true)) {
            $delivery->forceFill(['status' => $delivery->send_started_at ? 'uncertain' : 'failed',
                'reason_code' => $delivery->send_started_at ? 'worker_interrupted_after_send_claim' : 'worker_exhausted'])->save();
        }
    }
}
