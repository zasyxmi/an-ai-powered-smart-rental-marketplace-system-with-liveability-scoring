<?php

namespace App\Services;

use App\Models\RentalPaymentSchedule;
use Carbon\CarbonImmutable;

class PaymentReminderEligibility
{
    public const STAGES = ['upcoming_3_days', 'due_today', 'overdue_1_day'];

    public function __construct(private RentalBillSummaryService $bills) {}

    public function today(): CarbonImmutable
    {
        return CarbonImmutable::now('Asia/Kuala_Lumpur')->startOfDay();
    }

    public function stage(string $due): ?string
    {
        $today = $this->today();

        return match ($due) {
            $today->addDays(3)->toDateString() => 'upcoming_3_days',
            $today->toDateString() => 'due_today',
            $today->subDay()->toDateString() => 'overdue_1_day',
            default => null,
        };
    }

    /** @return array{eligible: bool, reason: ?string, data: ?array<string, mixed>} */
    public function inspect(int $billId, string $stage, string $channel, ?int $recipientId = null): array
    {
        $no = static fn (string $reason): array => ['eligible' => false, 'reason' => $reason, 'data' => null];
        $bill = RentalPaymentSchedule::with(['rental.customer', 'rental.rentalApplication.tenantProfile', 'rental.property:id,title'])->find($billId);
        if (! $bill) {
            return $no('bill_missing');
        }
        if (! in_array($channel, ['in_app', 'gmail'], true) || ! in_array($stage, self::STAGES, true)) {
            return $no('invalid_stage_or_channel');
        }
        $rental = $bill->rental;
        $tenant = $rental?->customer;
        if (! $tenant || $tenant->role !== 'tenant' || $tenant->account_status !== 'active' || ! $tenant->hasVerifiedEmail()
            || ($recipientId !== null && $recipientId !== (int) $tenant->id)
            || (int) $rental->rentalApplication?->tenantProfile?->user_id !== (int) $tenant->id) {
            return $no('recipient_ineligible');
        }
        if ($channel === 'gmail' && (! is_string($tenant->email) || ! filter_var($tenant->email, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $tenant->email))) {
            return $no('recipient_email_invalid');
        }
        if ($bill->status === 'paid' || $bill->paid_at !== null) {
            return $no('bill_settled');
        }
        if (! in_array($bill->status, ['scheduled', 'unpaid', 'overdue'], true)) {
            return $no('bill_ineligible');
        }
        if ($bill->currency !== 'MYR' || ($rental->currency ?? 'MYR') !== 'MYR') {
            return $no('invalid_currency');
        }
        if (! $bill->period_start || ! $bill->period_end || $bill->period_end->lessThan($bill->period_start)) {
            return $no('invalid_bill_period');
        }
        if (! $bill->due_date || $this->stage($bill->due_date->toDateString()) !== $stage) {
            return $no('stage_expired');
        }
        if ($bill->paymentTransactions()->where('status', 'successful')->whereNotNull('verified_at')->exists()) {
            return $no('payment_verified');
        }
        try {
            $summary = $this->bills->summarize($rental);
        } catch (\UnexpectedValueException) {
            return $no('invalid_bill_amount');
        }
        $row = $summary['bills'][$bill->id] ?? null;
        if (! $row || ! $row['eligible']) {
            return $no('tenancy_ineligible');
        }
        if ($row['remaining'] === '0.00') {
            return $no('bill_settled');
        }
        $pending = $bill->paymentTransactions()->whereIn('status', ['pending', 'verification_required'])->exists();
        $message = $pending ? 'Your rental payment is not yet confirmed. If you have already paid, please check your payment status.'
            : match ($stage) {
                'upcoming_3_days' => 'Your monthly rental payment is due in three days.',
                'due_today' => 'Your monthly rental payment is due today.',
                default => 'This rental bill has an outstanding balance. If you have already paid, please check your payment status.',
            };
        $base = config('app.url');
        $parts = is_string($base) ? parse_url($base) : false;
        $local = is_array($parts) && in_array($parts['host'] ?? '', ['localhost', '127.0.0.1', '[::1]'], true);
        if (! is_string($base) || ! filter_var($base, FILTER_VALIDATE_URL) || ! is_array($parts)
            || array_intersect(array_keys($parts), ['user', 'pass', 'query', 'fragment']) !== []
            || ! (($parts['scheme'] ?? '') === 'https' || ($local && ($parts['scheme'] ?? '') === 'http'))) {
            return $no('invalid_application_url');
        }
        $url = rtrim($base, '/').route('tenant.bills.show', ['tenancy' => $rental->id, 'bill' => $bill->id], false);

        return ['eligible' => true, 'reason' => null, 'data' => ['bill_id' => $bill->id, 'recipient_id' => $tenant->id, 'stage' => $stage,
            'due_date' => $bill->due_date->toDateString(), 'amount' => $row['remaining'], 'gross_amount' => $row['amount'],
            'currency' => $bill->currency, 'period_start' => $bill->period_start->toDateString(), 'period_end' => $bill->period_end->toDateString(),
            'tenant_name' => mb_substr($tenant->name ?? 'Tenant', 0, 150), 'email' => $tenant->email,
            'property_title' => mb_substr($rental->property?->title ?? 'Tenancy #'.$rental->id, 0, 200),
            'message' => $message, 'pending_verification' => $pending, 'url' => $url, 'created_at' => now()->toIso8601String()]];
    }
}
