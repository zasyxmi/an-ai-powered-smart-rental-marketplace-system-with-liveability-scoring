<?php

namespace App\Services;

use App\Models\PaymentReminderDelivery;
use App\Models\PaymentTransaction;
use App\Models\Rental;
use App\Services\Payments\LandlordPaymentHistoryService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class AdminFinancialOverviewService
{
    public function __construct(private LandlordPaymentHistoryService $history, private RentalBillSummaryService $bills) {}

    /** Read-only dashboard projection. Monetary totals remain integer sen.
     * @return array<string, mixed>
     */
    public function build(?CarbonImmutable $start, CarbonImmutable $now, ?CarbonImmutable $snapshotAt = null): array
    {
        $boundary = $start?->timezone(config('app.timezone'));
        $end = $now->timezone(config('app.timezone'));
        $verified = $this->verifiedPayments();
        $period = (clone $verified)->when($boundary, fn ($query) => $query->where('paid_at', '>=', $boundary))->where('paid_at', '<=', $end);
        $totals = ['gross' => 0, 'fees' => 0, 'allocation' => 0, 'count' => 0, 'missing_allocations' => 0];
        $monthly = [];
        $buckets = [];
        $daily = $start !== null && $start->diffInDays($now) <= 31;
        $first = $start;
        foreach ($period->select(['id', 'amount_minor', 'paid_at', 'allocation_snapshot', 'allocation_recognized_at'])->lazyById(200) as $payment) {
            $paidAt = $payment->paid_at->toImmutable()->timezone('Asia/Kuala_Lumpur');
            $first = $first === null || $paidAt < $first ? $paidAt : $first;
            $key = $paidAt->format($daily ? 'Y-m-d' : 'Y-m');
            $month = $paidAt->format('Y-m');
            $buckets[$key] ??= ['payments' => 0, 'fees' => 0];
            $monthly[$month] ??= ['payments' => 0, 'fees' => 0];
            $totals['gross'] += $payment->amount_minor;
            $totals['count']++;
            $buckets[$key]['payments'] += $payment->amount_minor;
            $monthly[$month]['payments'] += $payment->amount_minor;
            $snapshot = $this->recognizedAllocation($payment);
            if ($snapshot !== null) {
                $totals['fees'] += $snapshot['commission_minor'];
                $totals['allocation'] += $snapshot['landlord_minor'];
                if ($buckets[$key]['fees'] !== null) {
                    $buckets[$key]['fees'] += $snapshot['commission_minor'];
                }
                if ($monthly[$month]['fees'] !== null) {
                    $monthly[$month]['fees'] += $snapshot['commission_minor'];
                }
            } else {
                $totals['missing_allocations']++;
                $buckets[$key]['fees'] = null;
                $monthly[$month]['fees'] = null;
            }
        }
        $chart = ['keys' => [], 'labels' => [], 'payments' => [], 'fees' => [], 'environment' => 'sandbox', 'unit' => 'MYR_minor'];
        $first ??= $now;
        for ($date = $daily ? $first->startOfDay() : $first->startOfMonth(); $date <= $now; $date = $daily ? $date->addDay() : $date->addMonth()) {
            $key = $date->format($daily ? 'Y-m-d' : 'Y-m');
            $chart['keys'][] = $key;
            $chart['labels'][] = $date->format($daily ? 'd M' : 'M Y');
            $chart['payments'][] = $buckets[$key]['payments'] ?? 0;
            $chart['fees'][] = array_key_exists($key, $buckets) ? $buckets[$key]['fees'] : 0;
        }
        $obligations = $this->billSnapshot($snapshotAt ?? $now);
        $statuses = PaymentTransaction::selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status')->all();
        $environmentCounts = PaymentTransaction::selectRaw('environment, COUNT(*) as total')->groupBy('environment')->pluck('total', 'environment')->all();
        $historicalFailures = PaymentTransaction::where('status', 'failed')->when($boundary, fn ($query) => $query->where('updated_at', '>=', $boundary))->where('updated_at', '<=', $end)->count();
        $reminders = PaymentReminderDelivery::selectRaw('channel, status, COUNT(*) as total, SUM(CASE WHEN accepted_at IS NOT NULL THEN 1 ELSE 0 END) as acknowledged')->groupBy('channel', 'status')->get();
        $reminderCounts = [];
        $acknowledged = ['gmail' => 0, 'in_app' => 0];
        foreach ($reminders as $record) {
            $reminderCounts[$record->channel][$record->status] = (int) $record->total;
            if ($record->channel === 'gmail' && $record->status === 'gmail_accepted') {
                $acknowledged['gmail'] += (int) $record->acknowledged;
            }
            if ($record->channel === 'in_app' && $record->status === 'in_app_committed') {
                $acknowledged['in_app'] += (int) $record->acknowledged;
            }
        }

        $verifiedCurrent = (clone $verified)->where('paid_at', '<=', ($snapshotAt ?? $now)->timezone(config('app.timezone')))->count();

        return ['totals' => $totals, 'monthly' => $monthly, 'chart' => $chart, 'obligations' => $obligations, 'statuses' => $statuses,
            'verified_current' => $verifiedCurrent, 'uncredited_successful' => max(0, (int) ($statuses['successful'] ?? 0) - $verifiedCurrent),
            'unresolved' => array_sum(array_intersect_key($statuses, array_flip(PaymentTransaction::UNRESOLVED))),
            'historical_failures' => $historicalFailures, 'environments' => $environmentCounts,
            'unsupported_environment_count' => array_sum($environmentCounts) - (int) ($environmentCounts['sandbox'] ?? 0),
            'reminders' => $reminderCounts, 'acknowledged' => $acknowledged];
    }

    public function billSnapshot(CarbonImmutable $now): array
    {
        $obligations = ['outstanding' => 0, 'outstanding_count' => 0, 'overdue' => 0, 'overdue_amount' => 0, 'upcoming' => 0, 'inconsistent' => 0, 'total' => 0, 'paid' => 0];
        foreach (Rental::with(['paymentSchedules', 'payments.verifiedProviderPayment.paymentTransaction'])->lazyById(100) as $rental) {
            try {
                $summary = $this->bills->summarize($rental);
            } catch (\UnexpectedValueException) {
                $obligations['total'] += $rental->paymentSchedules->count();
                $obligations['inconsistent'] += $rental->paymentSchedules->count();

                continue;
            }
            foreach ($summary['bills'] as $row) {
                $obligations['total']++;
                $state = $this->billState($row, $now);
                $remaining = $this->bills->cents($row['remaining']);
                match ($state) {
                    'paid' => $obligations['paid']++,
                    'review' => $obligations['inconsistent']++,
                    'upcoming' => $obligations['upcoming'] += $remaining,
                    'due', 'overdue' => $obligations['outstanding'] += $remaining,
                    default => null,
                };
                if (in_array($state, ['due', 'overdue'], true)) {
                    $obligations['outstanding_count']++;
                }
                if ($state === 'overdue') {
                    $obligations['overdue']++;
                    $obligations['overdue_amount'] += $remaining;
                }
            }
        }

        return $obligations;
    }

    public function billState(array $row, CarbonImmutable $now): string
    {
        $bill = $row['bill'];
        $remaining = $this->bills->cents($row['remaining']);

        return match (true) {
            $bill->currency !== 'MYR', $bill->status === 'paid' && $remaining > 0 => 'review',
            $remaining === 0 && $this->bills->cents($row['confirmed']) > 0 => 'paid',
            ! $row['checkout_eligible'] => 'non_payable',
            $bill->due_date->toDateString() > $now->toDateString() => 'upcoming',
            $bill->due_date->toDateString() < $now->toDateString() => 'overdue',
            default => 'due',
        };
    }

    /** @return array{commission_minor: int, landlord_minor: int}|null */
    public function recognizedAllocation(PaymentTransaction $payment): ?array
    {
        $snapshot = $payment->allocation_snapshot;
        if ($payment->allocation_recognized_at === null || ! is_int($snapshot['commission_minor'] ?? null)
            || ! is_int($snapshot['landlord_minor'] ?? null) || $snapshot['commission_minor'] < 0
            || $snapshot['landlord_minor'] < 0 || $payment->amount_minor !== $snapshot['commission_minor'] + $snapshot['landlord_minor']) {
            return null;
        }

        return ['commission_minor' => $snapshot['commission_minor'], 'landlord_minor' => $snapshot['landlord_minor']];
    }

    public function verifiedPayments(): Builder
    {
        $projection = $this->history->withVerifiedCredit(PaymentTransaction::query())->withoutEagerLoads()->toBase();

        return PaymentTransaction::whereIn('id', DB::query()->fromSub($projection, 'evidence')->where('credited', 1)->select('id'))
            ->whereNotNull('verified_at')->whereNotNull('paid_at')
            ->whereHas('rentalBill.rental', fn ($query) => $query->whereColumn('rentals.customer_id', 'payment_transactions.payer_id'))
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('payments as credit')->join('provider_payments as proof', 'proof.id', '=', 'credit.verified_provider_payment_id')
                ->whereColumn('proof.payment_transaction_id', 'payment_transactions.id')->whereColumn('credit.rental_payment_schedule_id', 'payment_transactions.rental_bill_id')
                ->whereNull('proof.review_reason')->where('proof.channel', 'FPX B2C'));
    }
}
