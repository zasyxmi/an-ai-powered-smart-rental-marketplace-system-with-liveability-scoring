<?php

namespace App\Services;

use App\Contracts\Payments\PaymentGatewayInterface;
use App\Exceptions\PaymentTransactionException;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\User;
use App\Services\Payments\MoneyConverter;
use App\Services\Payments\PaymentAllocationService;
use App\Services\Payments\ToyyibPaySplitPolicy;
use Carbon\CarbonImmutable;

class TenantPortalService
{
    public function __construct(private RentalBillSummaryService $bills, private PaymentGatewayInterface $gateway,
        private MoneyConverter $money, private PaymentAllocationService $allocations, private ToyyibPaySplitPolicy $splits) {}

    /** Read-only presentation of existing checkout guards; the POST always revalidates. @return array<string, mixed> */
    public function payment(User $user, Rental $rental, array $row): array
    {
        $bill = $row['bill'];
        $bill->setRelation('rental', $rental);
        $bill->loadMissing('paymentTransactions');
        $attempts = $bill->paymentTransactions;
        $attempt = $attempts->whereIn('status', ['initiated', 'pending', 'verification_required'])->sortBy('id')->first();
        $processing = $attempt !== null || $attempts->contains(fn ($a) => $a->status === 'successful' || (in_array($a->status, ['failed', 'cancelled'], true) && ($a->provider_dispatched_at !== null || $a->provider_bill_code !== null)));
        $today = CarbonImmutable::now('Asia/Kuala_Lumpur')->startOfDay();
        $paid = $row['label'] === 'Verified paid';
        $label = match (true) {
            $paid => 'Paid',
            $rental->excludesRentalPeriod($bill->period_start->toDateString()) => 'Excluded by termination',
            $processing || $bill->status === 'paid' || $bill->paid_at !== null => 'Payment Processing',
            ! $row['eligible'] => 'Non-payable',
            $bill->due_date->toDateString() < $today->toDateString() => 'Overdue',
            $bill->due_date->toDateString() === $today->toDateString() => 'Due Today',
            $bill->due_date->toDateString() <= $today->addDays(3)->toDateString() => 'Due Soon',
            default => 'Upcoming',
        };
        $result = ['row' => $row, 'rental' => $rental, 'label' => $label, 'can_pay' => false, 'action' => 'View Bill',
            'url' => route('tenant.bills.show', ['tenancy' => $rental->id, 'bill' => $bill->id]),
            'reason' => 'This bill is not available for checkout. Review the bill for details.'];
        if ($paid) {
            return array_replace($result, ['reason' => 'Your verified payment covers this bill.']);
        }
        if (! $row['checkout_eligible'] || $row['confirmed'] !== '0.00' || $user->role !== 'tenant' || $user->account_status !== 'active'
            || (int) $rental->customer_id !== (int) $user->id || $attempts->contains(fn ($a) => $a->status === 'successful'
                || (in_array($a->status, ['failed', 'cancelled'], true) && ($a->provider_dispatched_at !== null || $a->provider_bill_code !== null)))) {
            return $result;
        }
        try {
            $this->gateway->validateCheckout($user);
            $amount = $this->money->toMinor($bill->amount_due, $bill->currency);
            if ($attempt) {
                if ((int) $attempt->payer_id !== (int) $user->id || $attempt->amount_minor !== $amount || $attempt->currency !== $bill->currency
                    || $attempt->provider !== 'toyyibpay' || $attempt->environment !== 'sandbox' || $attempt->payment_source !== 'manual') {
                    return $result;
                }
                if ($attempt->status === 'pending' && $attempt->provider_bill_code !== null) {
                    $this->gateway->checkoutUrl($attempt->provider_bill_code);

                    return array_replace($result, ['can_pay' => true, 'action' => 'Continue Payment', 'reason' => 'Already paid? Check payment status before continuing an unfinished checkout.']);
                }
                if ($attempt->status !== 'initiated' || $attempt->provider_dispatched_at !== null || $attempt->provider_bill_code !== null) {
                    return array_replace($result, ['reason' => 'Your payment needs verification. Please do not pay again.']);
                }
            }
            $allocation = $attempt ? $attempt->allocation_snapshot : $this->allocations->snapshot($bill, $amount);
            $this->splits->requestFields($allocation, $amount);
        } catch (PaymentTransactionException|\InvalidArgumentException) {
            return array_replace($result, ['reason' => 'Checkout is unavailable. Review your contact details or contact support.']);
        }

        return array_replace($result, ['can_pay' => true, 'action' => 'Pay Rent', 'reason' => $row['future'] ? 'You can pay this existing bill early, before its deadline.' : 'Pay this monthly bill securely through checkout.']);
    }

    /** @return array<string, mixed> */
    public function dashboard(User $user): array
    {
        $active = 0;
        $awaiting = 0;
        $outstanding = 0;
        $current = [];
        $proposals = [];
        $next = null;
        $query = Rental::where('customer_id', $user->id)->whereHas('rentalApplication.tenantProfile', fn ($q) => $q->where('user_id', $user->id));
        foreach ($query->with(['property.images' => fn ($q) => $q->orderBy('sort_order')->orderBy('id')->limit(1),
            'property.landlordProfile', 'paymentSchedules.paymentTransactions', 'payments.verifiedProviderPayment.paymentTransaction'])->lazyByIdDesc(100) as $rental) {
            $summary = $this->bills->summarize($rental);
            $outstanding += $this->bills->cents($summary['outstanding']);
            if ($rental->status === 'active' && $rental->customer_accepted_at && $rental->activated_at) {
                $active++;
                if (count($current) < 4) {
                    $current[] = $rental;
                }
            } elseif ($rental->status === 'awaiting_acceptance') {
                $awaiting++;
                if (count($proposals) < 4) {
                    $proposals[] = $rental;
                }
            }
            foreach ($summary['bills'] as $row) {
                if ($row['eligible'] && $this->bills->cents($row['remaining']) > 0
                    && ($next === null || $row['bill']->due_date->lt($next['row']['bill']->due_date))) {
                    $next = ['row' => $row, 'rental' => $rental];
                }
            }
        }
        $notifications = app(RentalApplicationNotificationService::class)->visible($user);
        $applicationCounts = RentalApplication::whereHas('tenantProfile', fn ($q) => $q->where('user_id', $user->id))
            ->whereIn('status', ['pending', 'approved'])->whereNull('reservation_released_at')
            ->selectRaw('status, COUNT(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status');

        return ['active' => $active, 'awaiting' => $awaiting, 'outstanding' => $this->bills->money($outstanding),
            'rentals' => $current ?: $proposals, 'payment' => $next ? $this->payment($user, $next['rental'], $next['row']) : null,
            'pending' => (int) ($applicationCounts['pending'] ?? 0), 'approved' => (int) ($applicationCounts['approved'] ?? 0),
            'activity' => $notifications->latest()->limit(4)->get(['id', 'type', 'data', 'read_at', 'created_at'])];
    }
}
