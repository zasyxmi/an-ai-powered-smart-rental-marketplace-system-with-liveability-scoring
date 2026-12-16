<?php

namespace App\Console\Commands;

use App\Models\PaymentReminderDelivery;
use App\Services\PaymentReminderService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('payment-reminders:delivery {id} {--send : Explicitly process this one eligible pending/retryable Gmail ledger entry after confirmation}')]
#[Description('Local delivery review by internal ledger ID; default read-only; uncertain sends are never retried')]
class InspectPaymentReminder extends Command
{
    public function handle(PaymentReminderService $reminders): int
    {
        if (! app()->environment('local')) {
            $this->error('Restricted to local development.');

            return self::FAILURE;
        }
        $id = filter_var($this->argument('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $delivery = $id === false ? null : PaymentReminderDelivery::find($id);
        if (! $delivery) {
            $this->error('Delivery record unavailable.');

            return self::FAILURE;
        }
        if ($this->option('send')) {
            if (! $this->confirm('Process this one Gmail reminder? This may send a real email to its authorized tenant.', false)) {
                $this->line('Cancelled. No request made.');

                return self::FAILURE;
            }
            $result = $reminders->deliver($delivery->id);
            $this->line('Processing result: '.$result);
            $delivery->refresh();
        }
        $this->line(json_encode(['id' => $delivery->id, 'stage' => $delivery->stage, 'channel' => $delivery->channel, 'status' => $delivery->status,
            'attempts' => $delivery->attempts, 'reason' => $delivery->reason_code, 'send_claimed' => $delivery->send_started_at !== null,
            'gmail_accepted' => $delivery->status === 'gmail_accepted'], JSON_THROW_ON_ERROR));
        $this->line('Gmail acceptance does not prove inbox delivery or reading. No credentials or email content displayed.');

        return self::SUCCESS;
    }
}
