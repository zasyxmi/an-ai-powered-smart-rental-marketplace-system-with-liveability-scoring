<?php

namespace App\Services;

use App\Exceptions\GmailApiException;
use App\Jobs\SendRentalPaymentReminder;
use App\Models\PaymentReminderDelivery;
use App\Models\Rental;
use App\Models\RentalPaymentSchedule;
use App\Models\User;
use App\Notifications\RentalPaymentDueReminder;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class PaymentReminderService
{
    public function __construct(private PaymentReminderEligibility $eligibility, private GmailApiService $gmail) {}

    private function enabled(string $channel): bool
    {
        return config('payment_reminders.enabled') === true && match ($channel) {
            'in_app' => config('payment_reminders.in_app_enabled') === true,
            'gmail' => config('payment_reminders.email_enabled') === true && config('gmail.enabled') === true,
            default => false,
        };
    }

    /** Locks follow financial reconciliation's tenancy -> bill order; never held over HTTP. */
    private function lockBill(int $id): ?RentalPaymentSchedule
    {
        $rentalId = RentalPaymentSchedule::whereKey($id)->value('rental_id');
        if (! $rentalId || ! Rental::whereKey($rentalId)->lockForUpdate()->first()) {
            return null;
        }

        return RentalPaymentSchedule::whereKey($id)->lockForUpdate()->first();
    }

    /** @return array<string, mixed> */
    public function dispatch(bool $dryRun = false, ?int $billId = null, ?string $onlyChannel = null): array
    {
        $metrics = ['enabled' => config('payment_reminders.enabled') === true, 'dry_run' => $dryRun, 'scanned' => 0,
            'eligible' => 0, 'in_app_committed' => 0, 'gmail_queued' => 0, 'duplicates' => 0, 'ineligible' => 0, 'errors' => 0,
            'gmail_disabled' => ! $this->enabled('gmail'), 'ledger_available' => null, 'deduplication_checked' => false,
            'ineligible_reasons' => [], 'error_reasons' => [], 'warnings' => []];
        if (! $metrics['enabled']) {
            return $metrics;
        }
        if ($onlyChannel !== null && ! in_array($onlyChannel, ['in_app', 'gmail'], true)) {
            throw new \InvalidArgumentException('Unsupported reminder channel.');
        }
        $metrics['ledger_available'] = Schema::hasTable('payment_reminder_deliveries');
        if (! $metrics['ledger_available']) {
            $metrics['warnings'][] = 'reminder_ledger_missing';
            if (! $dryRun) {
                $metrics['errors']++;
                $metrics['error_reasons']['reminder_ledger_missing'] = 1;

                return $metrics;
            }
            $metrics['warnings'][] = 'eligibility_preview_only_duplicates_not_checked';
        }
        $metrics['deduplication_checked'] = $metrics['ledger_available'];
        $dates = [$this->eligibility->today()->addDays(3)->toDateString(), $this->eligibility->today()->toDateString(), $this->eligibility->today()->subDay()->toDateString()];
        $query = RentalPaymentSchedule::whereIn('status', ['scheduled', 'unpaid', 'overdue'])->where(function ($query) use ($dates): void {
            foreach ($dates as $date) {
                $query->orWhereDate('due_date', $date);
            }
        });
        if ($billId !== null) {
            $query->whereKey($billId);
        }
        $query->select(['id', 'due_date'])->chunkById(100, function ($bills) use (&$metrics, $dryRun, $onlyChannel): void {
            foreach ($bills as $bill) {
                $metrics['scanned']++;
                try {
                    $stage = $bill->due_date ? $this->eligibility->stage($bill->due_date->toDateString()) : null;
                } catch (InvalidFormatException) {
                    $metrics['ineligible']++;
                    $metrics['ineligible_reasons']['invalid_due_date'] = ($metrics['ineligible_reasons']['invalid_due_date'] ?? 0) + 1;

                    continue;
                }
                if ($stage === null) {
                    $metrics['ineligible']++;
                    $metrics['ineligible_reasons']['outside_reminder_window'] = ($metrics['ineligible_reasons']['outside_reminder_window'] ?? 0) + 1;

                    continue;
                }
                foreach ($onlyChannel ? [$onlyChannel] : ['in_app', 'gmail'] as $channel) {
                    if (! $this->enabled($channel)) {
                        continue;
                    }
                    try {
                        if ($dryRun) {
                            $check = $this->eligibility->inspect($bill->id, $stage, $channel);
                            if (! $check['eligible']) {
                                $metrics['ineligible']++;
                                $reason = $check['reason'];
                                $metrics['ineligible_reasons'][$reason] = ($metrics['ineligible_reasons'][$reason] ?? 0) + 1;

                                continue;
                            }
                            $exists = $metrics['ledger_available'] && PaymentReminderDelivery::where('rental_payment_schedule_id', $bill->id)->where('stage', $stage)->where('channel', $channel)->exists();
                            $metrics[$exists ? 'duplicates' : 'eligible']++;

                            continue;
                        }
                        $result = DB::transaction(function () use ($bill, $stage, $channel): string {
                            if (! $this->lockBill($bill->id)) {
                                return 'ineligible';
                            }
                            $check = $this->eligibility->inspect($bill->id, $stage, $channel);
                            if (! $check['eligible']) {
                                return 'ineligible';
                            }
                            if (PaymentReminderDelivery::where('rental_payment_schedule_id', $bill->id)->where('stage', $stage)->where('channel', $channel)->lockForUpdate()->first()) {
                                return 'duplicates';
                            }
                            $delivery = new PaymentReminderDelivery;
                            $delivery->forceFill(['rental_payment_schedule_id' => $bill->id, 'recipient_id' => $check['data']['recipient_id'],
                                'stage' => $stage, 'channel' => $channel, 'status' => 'pending', 'notification_id' => (string) Str::uuid()])->save();
                            if ($channel === 'in_app') {
                                $notification = new RentalPaymentDueReminder($check['data']);
                                $notification->id = $delivery->notification_id;
                                User::findOrFail($delivery->recipient_id)->notifyNow($notification);
                                $delivery->forceFill(['status' => 'in_app_committed', 'attempts' => 1, 'accepted_at' => now()])->save();

                                return 'in_app_committed';
                            }
                            $connection = config('queue.connections.database.connection');
                            if (config('queue.connections.database.driver') !== 'database' || ($connection !== null && $connection !== config('database.default'))) {
                                throw new \RuntimeException('Reminder queue must share the ledger database for atomic dispatch.');
                            }
                            Bus::dispatch((new SendRentalPaymentReminder($delivery->id))->onConnection('database')->onQueue('payment-reminders')->beforeCommit());

                            return 'gmail_queued';
                        }, 3);
                        if (in_array($result, ['in_app_committed', 'gmail_queued'], true)) {
                            $metrics['eligible']++;
                        }
                        $metrics[$result]++;
                    } catch (InvalidFormatException) {
                        $metrics['ineligible']++;
                        $metrics['ineligible_reasons']['invalid_bill_date'] = ($metrics['ineligible_reasons']['invalid_bill_date'] ?? 0) + 1;
                    } catch (\Throwable $exception) {
                        $metrics['errors']++;
                        $reason = $exception instanceof QueryException ? 'database_query_failed' : 'unexpected_exception';
                        $metrics['error_reasons'][$reason] = ($metrics['error_reasons'][$reason] ?? 0) + 1;
                        Log::warning('payment_reminders.dispatch_failed', ['dry_run' => $dryRun, 'channel' => $channel, 'stage' => $stage, 'reason' => $reason]);
                    }
                }
            }
        });

        return $metrics;
    }

    /** @return array<string, mixed>|null */
    private function claim(int $id): ?array
    {
        return DB::transaction(function () use ($id): ?array {
            $snapshot = PaymentReminderDelivery::find($id);
            if (! $snapshot || $snapshot->channel !== 'gmail') {
                return null;
            }
            $this->lockBill($snapshot->rental_payment_schedule_id);
            $delivery = PaymentReminderDelivery::whereKey($id)->lockForUpdate()->firstOrFail();
            if ($delivery->status === 'processing') {
                if (! $delivery->processing_started_at || $delivery->processing_started_at->greaterThan(now()->subMinutes(2))) {
                    return null;
                }
                if ($delivery->send_started_at !== null) {
                    $delivery->forceFill(['status' => 'uncertain', 'reason_code' => 'worker_interrupted_after_send_claim'])->save();

                    return null;
                }
            } elseif (! in_array($delivery->status, ['pending', 'retryable'], true)) {
                return null;
            }
            if (! $this->enabled('gmail')) {
                $delivery->forceFill(['status' => 'suppressed', 'reason_code' => 'delivery_disabled'])->save();

                return null;
            }
            $check = $this->eligibility->inspect($delivery->rental_payment_schedule_id, $delivery->stage, 'gmail', $delivery->recipient_id);
            if (! $check['eligible']) {
                $delivery->forceFill(['status' => 'suppressed', 'reason_code' => $check['reason']])->save();

                return null;
            }
            if ($delivery->attempts >= 3) {
                $delivery->forceFill(['status' => 'failed', 'reason_code' => 'retry_exhausted'])->save();

                return null;
            }
            $token = (string) Str::uuid();
            $delivery->forceFill(['status' => 'processing', 'processing_token' => $token, 'processing_started_at' => now(),
                'attempts' => $delivery->attempts + 1, 'reason_code' => null])->save();

            return ['token' => $token];
        }, 3);
    }

    private function finish(int $id, string $token, string $status, ?string $reason = null, ?string $providerId = null): string
    {
        $delivery = PaymentReminderDelivery::findOrFail($id);
        if ($status === 'retryable' && $delivery->attempts >= 3) {
            $status = 'failed';
            $reason = 'retry_exhausted';
        }
        PaymentReminderDelivery::whereKey($id)->where('status', 'processing')->where('processing_token', $token)->update([
            'status' => $status, 'reason_code' => $reason, 'provider_message_id' => $providerId,
            'accepted_at' => $status === 'gmail_accepted' ? now() : null, 'updated_at' => now(),
        ]);

        return PaymentReminderDelivery::findOrFail($id)->status;
    }

    /** One explicitly authorized delivery; never accepts an arbitrary email destination. */
    public function deliver(int $id): string
    {
        $claim = $this->claim($id);
        if (! $claim) {
            return PaymentReminderDelivery::find($id)?->status ?? 'missing';
        }
        $sendClaimed = false;
        try {
            $accessToken = $this->gmail->accessToken();
            $data = DB::transaction(function () use ($id, $claim): ?array {
                $snapshot = PaymentReminderDelivery::findOrFail($id);
                $this->lockBill($snapshot->rental_payment_schedule_id);
                $delivery = PaymentReminderDelivery::whereKey($id)->lockForUpdate()->firstOrFail();
                if ($delivery->status !== 'processing' || $delivery->processing_token !== $claim['token']) {
                    return null;
                }
                $check = $this->eligibility->inspect($delivery->rental_payment_schedule_id, $delivery->stage, 'gmail', $delivery->recipient_id);
                if (! $this->enabled('gmail') || ! $check['eligible']) {
                    $delivery->forceFill(['status' => 'suppressed', 'reason_code' => $check['reason'] ?? 'delivery_disabled'])->save();

                    return null;
                }
                $delivery->forceFill(['send_started_at' => now()])->save();

                return $check['data'];
            }, 3);
            if (! $data) {
                return PaymentReminderDelivery::findOrFail($id)->status;
            }
            $sendClaimed = true;
            $providerId = $this->gmail->send($data, $accessToken);

            return $this->finish($id, $claim['token'], 'gmail_accepted', providerId: $providerId);
        } catch (GmailApiException $exception) {
            return $this->finish($id, $claim['token'], $exception->uncertain ? 'uncertain' : ($exception->retryable ? 'retryable' : 'failed'), $exception->classification);
        } catch (\Throwable) {
            return $this->finish($id, $claim['token'], $sendClaimed ? 'uncertain' : 'failed', $sendClaimed ? 'gmail_send_uncertain' : 'worker_failure');
        }
    }
}
