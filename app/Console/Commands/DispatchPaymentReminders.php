<?php

namespace App\Console\Commands;

use App\Services\PaymentReminderService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

#[Signature('payment-reminders:dispatch {--dry-run : Read-only eligibility and deduplication preview} {--bill= : Restrict to an existing internal monthly bill ID} {--channel= : in_app or gmail}')]
#[Description('Inspect existing monthly bills and commit deduplicated reminders; never generate bills or send Gmail directly')]
class DispatchPaymentReminders extends Command
{
    public function handle(PaymentReminderService $reminders): int
    {
        $bill = $this->option('bill');
        if ($bill !== null && filter_var($bill, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            $this->error('Provide a positive internal rental bill ID.');

            return self::FAILURE;
        }
        try {
            $metrics = $reminders->dispatch((bool) $this->option('dry-run'), $bill === null ? null : (int) $bill, $this->option('channel'));
            $this->line(json_encode($metrics, JSON_THROW_ON_ERROR));
            if ($metrics['ledger_available'] === false) {
                $this->warn('Reminder delivery ledger is missing. Dry-run eligibility is provisional; duplicates cannot be checked. Real dispatch remains blocked until the existing migration is applied manually.');
            }
            $this->line('Queued does not mean Gmail accepted or delivered. No bills or financial records are modified.');

            return $metrics['errors'] > 0 ? self::FAILURE : self::SUCCESS;
        } catch (\Throwable) {
            Log::warning('payment_reminders.command_failed', ['dry_run' => (bool) $this->option('dry-run'), 'reason' => 'dispatch_unavailable']);
            $this->error('Reminder dispatch unavailable. No external send is performed by this command.');

            return self::FAILURE;
        }
    }
}
