<?php

namespace App\Services;

use App\Models\PaymentReminderDelivery;
use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\RentalPaymentSchedule;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class AdminUserDetailsService
{
    private const PAGE_SIZE = 10;

    private const BILL_RELATIONS = ['paymentSchedules', 'payments.verifiedProviderPayment.paymentTransaction'];

    public function __construct(
        private AdminFinancialOverviewService $finance,
        private AdminRecentActivityService $activities,
        private RentalBillSummaryService $bills,
        private SlotAvailabilityService $slots,
    ) {}

    /** @return array<string, string> */
    public function sections(User $user): array
    {
        $sections = ['overview' => 'Overview'];
        if ($user->role === User::ROLE_LANDLORD) {
            $sections['properties'] = 'Properties';
        }

        return $sections + ['applications' => 'Applications', 'tenancies' => 'Tenancies',
            'payments' => $user->role === User::ROLE_LANDLORD ? 'Collections' : 'Verified Payments']
            + ($user->role === User::ROLE_TENANT ? ['bills' => 'Rental Bills'] : [])
            + ['activities' => 'Recent Activities'];
    }

    /** @return array<string, mixed> */
    public function section(User $user, string $section, int $page): array
    {
        $landlord = $user->role === User::ROLE_LANDLORD;
        $rentals = Rental::where($landlord ? 'landlord_id' : 'customer_id', $user->id);
        $properties = Property::whereHas('landlordProfile', fn (Builder $profile) => $profile->where('user_id', $user->id));
        $applications = $landlord
            ? RentalApplication::where(function (Builder $query) use ($user, $properties): void {
                $query->whereIn('landlord_profile_id', $user->landlordProfile()->select('id'))
                    ->orWhere(function (Builder $fallback) use ($user, $properties): void {
                        $fallback->whereNull('landlord_profile_id')->where(function (Builder $owner) use ($user, $properties): void {
                            $owner->whereHas('rental', fn (Builder $rental) => $rental->where('landlord_id', $user->id))
                                ->orWhere(fn (Builder $current) => $current
                                    ->whereDoesntHave('rental', fn (Builder $rental) => $rental->whereNotNull('landlord_id'))
                                    ->whereIn('property_id', (clone $properties)->select('id')));
                        });
                    });
            })
            : RentalApplication::whereHas('tenantProfile', fn (Builder $profile) => $profile->where('user_id', $user->id));
        $now = CarbonImmutable::now('Asia/Kuala_Lumpur');
        $payments = fn (): Builder => $this->finance->verifiedPayments()
            ->where('paid_at', '<=', $now->timezone(config('app.timezone')))
            ->whereHas('rentalBill', fn (Builder $bill) => $bill->whereIn('rental_id', (clone $rentals)->select('id')));

        return match ($section) {
            'overview' => ['summary' => $this->overview($landlord, $rentals, $properties, $applications, $payments())],
            'properties' => $this->properties($properties, $page),
            'applications' => $this->applications($applications, $page),
            'tenancies' => $this->tenancies($rentals, $page),
            'payments' => $this->payments($payments(), $landlord, $page),
            'bills' => $this->billRecords($rentals, $payments(), $page),
            'activities' => ['activities' => $this->activities->latest($now, [
                'registration' => User::marketplaceAccounts()->whereKey($user->id),
                'submission' => $applications,
                'approval' => (clone $applications)->where('status', 'approved'),
                'rejection' => (clone $applications)->where('status', 'rejected'),
                'agreement' => $rentals,
                'acceptance' => $rentals,
                'activation' => $rentals,
                'payment' => $payments(),
            ] + ($landlord ? ['property' => $properties] : $this->reminders($user, $rentals)))],
        };
    }

    private function overview(bool $landlord, Builder $rentals, Builder $properties, Builder $applications, Builder $payments): array
    {
        $activeRentals = (clone $rentals)->where('status', 'active')->whereNotNull('customer_accepted_at')->whereNotNull('activated_at');
        $summary = [
            'Active tenancies' => $activeRentals->count(),
            $landlord ? 'Verified Sandbox collections' : 'Verified Sandbox payments' => $this->myr((int) $payments->sum('amount_minor')),
        ];
        if ($landlord) {
            $projection = $this->slots->withOccupancyDiagnostics($properties->select(['id', 'total_slots']));
            $capacity = DB::query()->fromSub($projection->toBase(), 'capacity')
                ->selectRaw('COUNT(*) AS properties, SUM(actual_occupied) AS occupied, SUM(actual_reserved) AS reserved, SUM(total_slots - COALESCE(actual_occupied, 0) - COALESCE(actual_reserved, 0)) AS available')
                ->selectRaw('MAX(CASE WHEN invalid_occupied OR invalid_reservations OR total_slots < 1 OR total_slots < COALESCE(actual_occupied, 0) + COALESCE(actual_reserved, 0) THEN 1 ELSE 0 END) AS invalid')->first();

            return ['Owned properties' => (int) $capacity->properties] + $summary + [
                'Occupied slots' => $capacity->invalid ? 'Unavailable' : (int) $capacity->occupied,
                'Reserved slots' => $capacity->invalid ? 'Unavailable' : (int) $capacity->reserved,
                'Available slots' => $capacity->invalid ? 'Unavailable' : (int) $capacity->available,
            ];
        }

        $outstanding = $future = 0;
        $inconsistent = false;
        foreach ($activeRentals->with(self::BILL_RELATIONS)->lazyById(50) as $rental) {
            foreach ($this->bills->summarize($rental)['bills'] as $row) {
                $bill = $row['bill'];
                if ($bill->currency !== 'MYR' || ($bill->status === 'paid' && $row['remaining'] !== '0.00')) {
                    $inconsistent = true;
                }
                if ($row['checkout_eligible']) {
                    if ($row['future']) {
                        $future += $this->bills->cents($row['remaining']);
                    } else {
                        $outstanding += $this->bills->cents($row['remaining']);
                    }
                }
            }
        }

        return ['Rental applications' => $applications->count()] + $summary + [
            'Outstanding rent' => $inconsistent ? 'Unavailable' : $this->myr($outstanding),
            'Future rental commitments' => $inconsistent ? 'Unavailable' : $this->myr($future),
        ];
    }

    private function properties(Builder $query, int $page): array
    {
        $query->select(['id', 'title', 'city', 'state', 'property_type', 'monthly_rent', 'pricing_type', 'status', 'total_slots', 'liveability_score', 'created_at'])
            ->with(['images' => fn ($images) => $images->select(['id', 'property_id', 'image_path', 'is_cover', 'sort_order'])
                ->orderByDesc('is_cover')->orderBy('sort_order')->orderBy('id')->limit(1)]);

        return $this->table(['Property', 'Location', 'Type', 'Monthly rent', 'Listing status', 'Capacity', 'Recorded Liveability', 'Created'],
            $this->paginate($this->slots->withOccupancyDiagnostics($query)->latest('created_at'), $page)->through(function (Property $property): array {
                $slots = $this->slots->overview($property);

                return ['image' => $property->images->first()?->displayUrl(), 'cells' => [
                    $property->title,
                    implode(', ', array_filter([$property->city, $property->state])) ?: '—',
                    $this->label($property->property_type),
                    'RM '.$property->monthly_rent.($property->pricing_type === 'per_pax' ? ' / person' : ' / unit'),
                    $this->label($property->status),
                    $slots['inconsistent'] || $property->invalid_occupied || $property->invalid_reservations ? 'Unavailable'
                        : "{$property->total_slots} total · {$slots['occupied']} occupied · {$slots['reserved']} reserved · {$slots['available']} available",
                    $property->liveability_score ?? '—',
                    $this->date($property->created_at),
                ]];
            }), 'No owned properties.');
    }

    private function applications(Builder $query, int $page): array
    {
        $query->select(['id', 'property_id', 'status', 'requested_slots', 'submitted_at', 'reviewed_at'])
            ->with('property:id,title')->latest('submitted_at');

        return $this->table(['Application', 'Property', 'Status', 'Occupants requested', 'Submitted', 'Decision recorded'],
            $this->paginate($query, $page)->through(fn (RentalApplication $application): array => ['url' => route('admin.applications.show', $application), 'cells' => [
                '#'.$application->id, $application->property?->title ?? '—', $this->label($application->status), $application->requested_slots ?? '—',
                $this->date($application->submitted_at),
                $this->date(in_array($application->status, ['approved', 'rejected'], true) ? $application->reviewed_at : null),
            ]]), 'No rental applications.');
    }

    private function tenancies(Builder $query, int $page): array
    {
        $query->select(['id', 'rental_application_id', 'agreement_snapshot', 'currency', 'monthly_rent', 'occupied_slots', 'start_date', 'end_date',
            'duration_months', 'customer_accepted_at', 'declined_at', 'agreement_created_at', 'status'])
            ->with('property:id,title')->latest('start_date');

        return $this->table(['Tenancy', 'Property', 'Agreed monthly rent', 'Occupants', 'Start', 'End', 'Months', 'Agreement', 'Tenancy status'],
            $this->paginate($query, $page)->through(fn (Rental $rental): array => ['url' => route('admin.tenancies.show', $rental), 'cells' => [
                '#'.$rental->id, $this->propertyName($rental), $rental->monthly_rent === null ? 'Unavailable' : ($rental->currency ?? 'MYR').' '.$rental->monthly_rent,
                $rental->occupied_slots ?? '—', $this->date($rental->start_date, false), $this->date($rental->end_date, false), $rental->duration_months ?? '—',
                match (true) {
                    $rental->customer_accepted_at !== null => 'Accepted',
                    $rental->declined_at !== null => 'Declined',
                    $rental->agreement_created_at !== null => 'Prepared',
                    default => '—',
                },
                $this->label($rental->status),
            ]]), 'No tenancy records.');
    }

    private function payments(Builder $query, bool $landlord, int $page): array
    {
        $query->select(['id', 'rental_bill_id', 'amount_minor', 'paid_at', 'environment', 'allocation_snapshot', 'allocation_recognized_at'])
            ->with(['rentalBill:id,rental_id,period_start,period_end', 'rentalBill.rental:id,rental_application_id,agreement_snapshot',
                'rentalBill.rental.property:id,title'])->latest('paid_at');
        $headers = ['Tenancy / Property', 'Billing period', 'Verified amount', 'Paid', 'Environment'];
        if ($landlord) {
            $headers = [...$headers, 'Recorded fee', 'Expected allocation'];
        }

        return $this->table($headers, $this->paginate($query, $page)->through(function (PaymentTransaction $payment) use ($landlord): array {
            $bill = $payment->rentalBill;
            $cells = [
                '#'.$bill->rental_id.' · '.$this->propertyName($bill->rental), $this->period($bill), $this->myr($payment->amount_minor),
                $this->date($payment->paid_at), $this->label($payment->environment),
            ];
            if ($landlord) {
                $allocation = $this->finance->recognizedAllocation($payment);
                $cells[] = $allocation === null ? 'Unavailable' : $this->myr($allocation['commission_minor']);
                $cells[] = $allocation === null ? 'Unavailable' : $this->myr($allocation['landlord_minor']);
            }

            return ['url' => route('admin.payments.transactions.show', $payment), 'cells' => $cells];
        }), 'No verified rental payments.');
    }

    private function billRecords(Builder $rentals, Builder $payments, int $page): array
    {
        $query = RentalPaymentSchedule::whereIn('rental_id', (clone $rentals)->select('id'))
            ->with(['rental.property:id,title', ...array_map(fn (string $relation): string => 'rental.'.$relation, self::BILL_RELATIONS)])
            ->latest('due_date');
        $records = $this->paginate($query, $page);
        $summaries = [];
        $evidence = $payments->whereIn('rental_bill_id', $records->getCollection()->pluck('id'))
            ->latest('paid_at')->latest('id')->get(['rental_bill_id', 'paid_at', 'environment'])->groupBy('rental_bill_id');

        return $this->table(['Bill / Property', 'Billing period', 'Due', 'Billed', 'Recognized credit', 'Remaining', 'Status', 'Provider payment'],
            $records->through(function (RentalPaymentSchedule $bill) use (&$summaries, $evidence): array {
                $summary = $summaries[$bill->rental_id] ??= $this->bills->summarize($bill->rental)['bills'];
                $row = $summary[$bill->id];
                $proof = $evidence->get($bill->id)?->first();

                return ['url' => route('admin.payments.bills.show', $bill), 'cells' => [
                    '#'.$bill->rental_id.'-'.$bill->billing_sequence.' · '.$this->propertyName($bill->rental), $this->period($bill), $this->date($bill->due_date, false),
                    $bill->currency.' '.$row['amount'], $bill->currency.' '.$row['confirmed'], $bill->currency.' '.$row['remaining'],
                    $bill->status === 'paid' && $row['remaining'] !== '0.00' ? 'Requires review' : $row['label'],
                    $proof === null ? '—' : $this->label($proof->environment).' · '.$this->date($proof->paid_at),
                ]];
            }), 'No rental bills.');
    }

    private function reminders(User $user, Builder $rentals): array
    {
        $reminders = PaymentReminderDelivery::where('recipient_id', $user->id)
            ->whereIn('rental_payment_schedule_id', RentalPaymentSchedule::whereIn('rental_id', (clone $rentals)->select('id'))->select('id'));

        return [
            'in_app' => (clone $reminders)->where('channel', 'in_app')->where('status', 'in_app_committed'),
            'gmail' => (clone $reminders)->where('channel', 'gmail')->where('status', 'gmail_accepted'),
        ];
    }

    private function paginate(Builder $query, int $page): LengthAwarePaginator
    {
        $total = $query->toBase()->getCountForPagination();
        $page = min($page, max(1, (int) ceil($total / self::PAGE_SIZE)));

        return $query->latest('id')->paginate(self::PAGE_SIZE, ['*'], 'record_page', $page, $total);
    }

    private function table(array $headers, LengthAwarePaginator $records, string $empty): array
    {
        return compact('headers', 'records', 'empty');
    }

    private function propertyName(Rental $rental): string
    {
        $recorded = $rental->agreement_snapshot['property']['title'] ?? null;

        return is_string($recorded) && $recorded !== '' ? $recorded : ($rental->property?->title ?? '—');
    }

    private function period(RentalPaymentSchedule $bill): string
    {
        return $this->date($bill->period_start, false).' – '.$this->date($bill->period_end, false);
    }

    private function date(?CarbonInterface $date, bool $withTime = true): string
    {
        return $withTime
            ? ($date?->copy()->timezone('Asia/Kuala_Lumpur')->format('d M Y, H:i') ?? '—')
            : ($date?->format('d M Y') ?? '—');
    }

    private function label(?string $status): string
    {
        return $status === null ? '—' : ucfirst(str_replace('_', ' ', $status));
    }

    private function myr(int $amount): string
    {
        return 'RM '.$this->bills->money($amount);
    }
}
