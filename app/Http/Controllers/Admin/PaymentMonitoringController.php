<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PaymentReminderDelivery;
use App\Models\PaymentTransaction;
use App\Models\ProviderPayment;
use App\Models\Rental;
use App\Models\RentalPaymentSchedule;
use App\Services\AdminFinancialOverviewService;
use App\Services\Payments\PaymentHistoryService;
use App\Services\Payments\ReceiptDataService;
use App\Services\RentalBillSummaryService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PaymentMonitoringController extends Controller
{
    public const PERIODS = ['30d' => 'Last 30 days', 'this_month' => 'This month', 'last_month' => 'Last month', 'all' => 'All time', 'custom' => 'Custom dates'];

    private const BILL_STATES = ['paid' => 'Fully credited', 'due' => 'Due today', 'overdue' => 'Overdue', 'upcoming' => 'Upcoming', 'review' => 'Requires review', 'non_payable' => 'Non-payable'];

    private const RENTAL_RELATIONS = ['rental.customer:id,name,role', 'rental.landlord:id,name,role', 'rental.property:id,title'];

    public function __construct(private AdminFinancialOverviewService $finance, private RentalBillSummaryService $bills, private ReceiptDataService $receipts) {}

    public function overview(Request $request): View
    {
        Gate::authorize('monitorPayments');
        $filters = $request->validate([
            'period' => ['nullable', 'string', Rule::in(array_keys(self::PERIODS))],
            'from' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d'],
            'to' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $now = $this->now();
        $period = $filters['period'] ?? '30d';
        [$start, $end] = match ($period) {
            'this_month' => [$now->startOfMonth(), $now],
            'last_month' => [$now->subMonthNoOverflow()->startOfMonth(), $now->startOfMonth()->subSecond()],
            'all' => [null, $now],
            'custom' => [CarbonImmutable::parse($filters['from'], $now->timezone), CarbonImmutable::parse($filters['to'], $now->timezone)->endOfDay()],
            default => [$now->subDays(29)->startOfDay(), $now],
        };
        if ($start && ($start > $now || $start->diffInDays($end) > 3660)) {
            throw ValidationException::withMessages(['from' => 'Choose a reporting period of up to ten years starting no later than today.']);
        }
        $data = $this->finance->build($start, $end->min($now), $now);
        $d = ['financialOverview' => $data, 'financial' => $data['totals'], 'money' => $this->bills, 'outstanding' => $this->bills->money($data['obligations']['outstanding'])];
        $periodLabel = $period === 'custom' ? $filters['from'].' to '.$filters['to'].' (MYT)' : self::PERIODS[$period];

        return view('admin.payments.overview', compact('d', 'period', 'filters', 'periodLabel'));
    }

    public function transactions(Request $request): View
    {
        Gate::authorize('monitorPayments');
        $sorts = ['newest' => 'Newest', 'oldest' => 'Oldest', 'high' => 'Highest amount', 'low' => 'Lowest amount', 'verified' => 'Recently verified'];
        $options = ['status' => PaymentHistoryService::LABELS + ['unresolved' => 'All unresolved'], 'verification' => ['verified' => 'Verified credit', 'uncredited' => 'Successful without recognized credit', 'not_verified' => 'No verified credit'],
            'environment' => $this->recordedOptions(PaymentTransaction::query(), 'environment'), 'provider' => $this->recordedOptions(PaymentTransaction::query(), 'provider')];
        $dates = ['initiated' => 'initiated_at', 'verified' => 'verified_at'];
        $filters = $this->filters($request, $sorts, $options, $dates, ['min_amount' => ['nullable', 'regex:/\A[0-9]{1,8}(?:\.[0-9]{1,2})?\z/'], 'max_amount' => ['nullable', 'regex:/\A[0-9]{1,8}(?:\.[0-9]{1,2})?\z/']]);
        $query = $this->transactionQuery();
        $verified = $this->finance->verifiedPayments()->select('payment_transactions.id');
        match ($filters['verification'] ?? null) {
            'verified' => $query->whereIn('id', clone $verified),
            'uncredited' => $query->where('status', 'successful')->whereNotIn('id', clone $verified),
            'not_verified' => $query->whereNotIn('id', clone $verified),
            default => null,
        };
        if (($filters['status'] ?? '') === 'unresolved') {
            $query->unresolved();
        } elseif (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        foreach (['environment', 'provider'] as $field) {
            if (isset($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (isset($filters['min_amount'],$filters['max_amount']) && $this->bills->cents($filters['min_amount']) > $this->bills->cents($filters['max_amount'])) {
            throw ValidationException::withMessages(['max_amount' => 'Maximum amount must be at least the minimum.']);
        }
        foreach (['min_amount' => '>=', 'max_amount' => '<='] as $key => $operator) {
            if (isset($filters[$key])) {
                $query->where('amount_minor', $operator, $this->bills->cents($filters[$key]));
            }
        }
        $this->dates($query, $filters, $dates, true);
        $this->filterRental($query, $filters, 'rentalBill.rental');
        $this->search($query, $filters['q'] ?? '', 'transactions');
        match ($filters['sort'] ?? 'newest') {
            'oldest' => $query->orderBy('initiated_at'), 'high' => $query->orderByDesc('amount_minor'), 'low' => $query->orderBy('amount_minor'),
            'verified' => $query->orderByDesc('verified_at'), default => $query->orderByDesc('initiated_at'),
        };
        $records = $query->orderByDesc('id')->paginate($this->perPage($filters))->appends($filters);
        $credits = (clone $verified)->whereKey($records->getCollection()->modelKeys())->pluck('payment_transactions.id')->flip();
        $records->through(fn (PaymentTransaction $record) => $this->transactionRow($record, $credits->has($record->id)));
        $headings = ['Reference', 'Bill', 'Tenant', 'Property', 'Amount', 'Gateway', 'Attempt status', 'Verification', 'Environment', 'Initiated (MYT)', 'Paid (MYT)'];
        $kind = 'transactions';
        $summary = [];

        return view('admin.payments.index', compact('records', 'filters', 'sorts', 'options', 'dates', 'headings', 'kind', 'summary'));
    }

    public function transaction(int $transaction): View
    {
        Gate::authorize('monitorPayments');
        $attempt = $this->transactionQuery(true)->findOrFail($transaction);
        $verified = $this->finance->verifiedPayments()->whereKey($attempt->id)->exists();
        $allocation = $verified ? $this->finance->recognizedAllocation($attempt) : null;
        $bill = $attempt->rentalBill;
        $rental = $bill?->rental;
        $balance = $bill ? $this->balance($bill) : null;
        $evidence = ProviderPayment::query()->where('payment_transaction_id', $attempt->id)->latest('id')->limit(10)
            ->get(['provider_status', 'reference_matches', 'amount_minor', 'created_at', 'review_reason']);
        $reference = $verified ? ($this->receipts->availableReferences([$attempt->id])[$attempt->id] ?? null) : null;
        $failure = match ($attempt->failure_code) {
            'termination_credit_review' => 'Verified Sandbox payment for an excluded rental period. Review the termination settlement.',
            'duplicate_payment_review','provider_reference_reuse','existing_settlement_review' => 'Duplicate or existing settlement requires review.',
            'reconciliation_database_failure' => 'Reconciliation could not be committed.',
            'verification_mismatched' => 'Recorded evidence did not match the attempt.',
            'verification_pending' => 'Provider confirmation is pending.',
            default => $attempt->failure_code ? 'A recorded processing issue requires review.' : null,
        };

        return view('admin.payments.show', compact('attempt', 'bill', 'rental', 'balance', 'verified', 'allocation', 'evidence', 'reference', 'failure') + [
            'kind' => 'transactions', 'money' => $this->bills,
        ]);
    }

    public function bills(Request $request): View
    {
        Gate::authorize('monitorPayments');
        $sorts = ['due_first' => 'Earliest due', 'due_last' => 'Latest due', 'newest' => 'Newest created'];
        $options = ['status' => array_combine(RentalPaymentSchedule::STATUSES, array_map('ucfirst', RentalPaymentSchedule::STATUSES)),
            'balance_state' => self::BILL_STATES + ['outstanding' => 'Currently outstanding']];
        $dates = ['due' => 'due_date', 'period_start' => 'period_start'];
        $filters = $this->filters($request, $sorts, $options, $dates);
        $filter = $filters['balance_state'] ?? null;
        $query = RentalPaymentSchedule::query()->with(self::RENTAL_RELATIONS)
            ->when($filters['status'] ?? null, fn (Builder $q, string $status) => $q->where('status', $status));
        $this->dates($query, $filters, $dates, false);
        $this->filterRental($query, $filters, 'rental');
        $this->search($query, $filters['q'] ?? '', 'bills');
        match ($filters['sort'] ?? 'due_first') {
            'due_last' => $query->orderByDesc('due_date'), 'newest' => $query->orderByDesc('created_at'), default => $query->orderBy('due_date'),
        };
        $query->orderByDesc('id');
        $snapshot = $this->finance->billSnapshot($this->now());
        $summary = ['Generated bills' => $snapshot['total'], 'Fully credited' => $snapshot['paid'], 'Outstanding' => $snapshot['outstanding_count'], 'Overdue' => $snapshot['overdue']];
        $perPage = $this->perPage($filters);
        if ($filter) {
            // Balance predicates depend on recognized credits, including legacy partial credits.
            $page = (int) ($filters['page'] ?? 1);
            $offset = ($page - 1) * $perPage;
            $total = 0;
            $items = [];
            $query->chunk(100, function ($batch) use ($filter, $offset, $perPage, &$total, &$items): void {
                foreach ($this->billRows($batch) as $row) {
                    if ($filter === $row['state'] || ($filter === 'outstanding' && in_array($row['state'], ['due', 'overdue'], true))) {
                        if ($total >= $offset && count($items) < $perPage) {
                            $items[] = $row;
                        }
                        $total++;
                    }
                }
            });
            $records = new LengthAwarePaginator($items, $total, $perPage, $page, ['path' => $request->url()]);
        } else {
            $records = $query->paginate($perPage);
            $records->setCollection(collect($this->billRows($records->getCollection())));
        }
        $records->appends($filters);
        $headings = ['Bill', 'Tenant', 'Property', 'Tenancy', 'Billing period', 'Billed', 'Recognized credits', 'Remaining', 'Due date', 'Recorded status', 'Balance state'];
        $kind = 'bills';

        return view('admin.payments.index', compact('records', 'filters', 'sorts', 'options', 'dates', 'headings', 'kind', 'summary'));
    }

    public function bill(int $bill): View
    {
        Gate::authorize('monitorPayments');
        $bill = RentalPaymentSchedule::query()->with(self::RENTAL_RELATIONS)->findOrFail($bill);
        $rental = $bill->rental;
        $balance = $this->balance($bill);
        $attempts = $this->transactionQuery()->where('rental_bill_id', $bill->id)->latest('id')->limit(15)->get();
        $verifiedIds = $this->finance->verifiedPayments()->whereKey($attempts->modelKeys())->pluck('id')->flip();
        $references = $this->receipts->availableReferences($verifiedIds->keys()->all());
        $reminders = $this->reminderQuery()->where('rental_payment_schedule_id', $bill->id)->latest('id')->limit(15)->get()->map($this->reminderRow(...));

        return view('admin.payments.show', compact('bill', 'rental', 'balance', 'attempts', 'verifiedIds', 'references', 'reminders') + ['kind' => 'bills', 'money' => $this->bills]);
    }

    public function reminders(Request $request): View
    {
        Gate::authorize('monitorPayments');
        $sorts = ['newest' => 'Newest recorded', 'oldest' => 'Oldest recorded'];
        $base = PaymentReminderDelivery::query();
        $options = [];
        foreach (['channel', 'stage', 'status'] as $field) {
            $options[$field] = $this->recordedOptions(clone $base, $field);
        }
        $options['status'] += ['failed' => 'Failed'];
        $dates = ['recorded' => 'created_at'];
        $filters = $this->filters($request, $sorts, $options, $dates);
        $query = $this->reminderQuery();
        foreach (array_keys($options) as $field) {
            if (isset($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        $this->dates($query, $filters, $dates, true);
        $this->filterRental($query, $filters, 'bill.rental');
        $this->search($query, $filters['q'] ?? '', 'reminders');
        $records = $query->orderBy('id', ($filters['sort'] ?? '') === 'oldest' ? 'asc' : 'desc')->paginate($this->perPage($filters))->appends($filters)->through($this->reminderRow(...));
        $counts = (clone $base)->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');
        $accepted = (clone $base)->whereNotNull('accepted_at')->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');
        $summary = ['Deliveries recorded' => $counts->sum(), 'In-app committed' => $accepted['in_app_committed'] ?? 0,
            'Gmail API accepted' => $accepted['gmail_accepted'] ?? 0, 'Failed' => $counts['failed'] ?? 0,
            'Pending or processing' => ($counts['pending'] ?? 0) + ($counts['processing'] ?? 0) + ($counts['retryable'] ?? 0),
            'Uncertain send outcome' => $counts['uncertain'] ?? 0];
        $headings = ['Bill', 'Tenant', 'Stage', 'Channel', 'State', 'Recorded (MYT)', 'Send started (MYT)', 'Accepted (MYT)', 'Attempts', 'Outcome'];
        $kind = 'reminders';

        return view('admin.payments.index', compact('records', 'filters', 'sorts', 'options', 'dates', 'headings', 'kind', 'summary'));
    }

    private function transactionQuery(bool $detail = false): Builder
    {
        $columns = ['id', 'transaction_reference', 'rental_bill_id', 'payer_id', 'amount_minor', 'currency', 'status', 'provider', 'environment', 'initiated_at', 'verified_at', 'paid_at'];
        if ($detail) {
            $columns = [...$columns, 'provider_dispatched_at', 'failure_code', 'allocation_snapshot', 'allocation_recognized_at'];
        }

        return PaymentTransaction::query()->select($columns)->with(['payer:id,name,role', 'rentalBill', ...array_map(fn (string $relation) => 'rentalBill.'.$relation, self::RENTAL_RELATIONS)]);
    }

    private function reminderQuery(): Builder
    {
        return PaymentReminderDelivery::query()->select(['id', 'rental_payment_schedule_id', 'recipient_id', 'stage', 'channel', 'status', 'attempts', 'created_at', 'send_started_at', 'accepted_at', 'reason_code'])
            ->with(['recipient:id,name', 'bill:id,rental_id,billing_sequence']);
    }

    private function filters(Request $request, array $sorts, array $options, array $dates, array $extra = []): array
    {
        $rules = ['q' => ['nullable', 'string', 'max:100'], 'sort' => ['nullable', 'string', Rule::in(array_keys($sorts))], 'page' => ['nullable', 'integer', 'between:1,2147483647'],
            'per_page' => ['nullable', Rule::in([10, 25, 50])]];
        foreach (['tenant_id', 'landlord_id', 'property_id', 'tenancy_id'] as $key) {
            $rules[$key] = ['nullable', 'integer', 'min:1'];
        }
        foreach ($options as $key => $values) {
            $rules[$key] = ['nullable', 'string', Rule::in(array_keys($values))];
        }
        foreach ($dates as $key => $column) {
            $rules[$key.'_from'] = ['nullable', 'date_format:Y-m-d'];
            $rules[$key.'_to'] = ['nullable', 'date_format:Y-m-d'];
        }

        return $request->validate($rules + $extra);
    }

    private function dates(Builder $query, array $filters, array $dates, bool $timestamps): void
    {
        $timezone = $this->now()->timezone;
        foreach ($dates as $key => $column) {
            $from = $filters[$key.'_from'] ?? null;
            $to = $filters[$key.'_to'] ?? null;
            if ($from && $to && $from > $to) {
                throw ValidationException::withMessages([$key.'_to' => 'End date must be on or after the start date.']);
            }
            if ($from) {
                $query->where($column, '>=', $timestamps ? CarbonImmutable::parse($from, $timezone)->utc() : $from);
            }
            if ($to) {
                $exclusive = CarbonImmutable::parse($to, $timezone)->addDay();
                $query->where($column, '<', $timestamps ? $exclusive->utc() : $exclusive->toDateString());
            }
        }
    }

    private function filterRental(Builder $query, array $filters, string $relation): void
    {
        if (isset($filters['tenancy_id'])) {
            $query->whereHas($relation, fn (Builder $rental) => $rental->whereKey($filters['tenancy_id']));
        }
        foreach (['tenant_id' => 'customer_id', 'landlord_id' => 'landlord_id', 'property_id' => 'property_id'] as $key => $column) {
            if (isset($filters[$key])) {
                $query->whereHas($relation, fn (Builder $rental) => $rental->where($column, $filters[$key]));
            }
        }
    }

    private function search(Builder $query, string $term, string $kind): void
    {
        if ($term === '') {
            return;
        }
        $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $id = filter_var(ltrim($term, '#'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $rental = match ($kind) {
            'transactions' => 'rentalBill.rental','reminders' => 'bill.rental',default => 'rental'
        };
        $query->where(function (Builder $q) use ($pattern, $term, $id, $kind, $rental): void {
            $q->whereHas($rental.'.property', fn (Builder $r) => $r->whereRaw("title LIKE ? ESCAPE '!'", [$pattern]));
            foreach (['customer', 'landlord'] as $person) {
                $q->orWhereHas($rental.'.'.$person, fn (Builder $r) => $r->whereRaw("name LIKE ? ESCAPE '!'", [$pattern]));
            }
            if ($kind === 'transactions') {
                foreach (['transaction_reference', 'provider_transaction_id', 'provider_bill_code'] as $field) {
                    $q->orWhereRaw("$field LIKE ? ESCAPE '!'", [$pattern]);
                }
            }
            if ($id !== false) {
                $q->orWhereKey($id)->orWhereHas($rental, fn (Builder $r) => $r->whereKey($id));
                if ($kind !== 'bills') {
                    $q->orWhere($kind === 'reminders' ? 'rental_payment_schedule_id' : 'rental_bill_id', $id);
                }
            }
            if (preg_match('/\A([1-9][0-9]{0,17})-([1-9][0-9]{0,8})\z/', $term, $parts)) {
                $billRef = fn (Builder $bill) => $bill->where('rental_id', $parts[1])->where('billing_sequence', $parts[2]);
                $kind === 'bills' ? $q->orWhere($billRef) : $q->orWhereHas($kind === 'reminders' ? 'bill' : 'rentalBill', $billRef);
            }
        });
    }

    private function recordedOptions(Builder $query, string $column): array
    {
        return $query->whereNotNull($column)->distinct()->orderBy($column)->limit(30)->pluck($column)
            ->mapWithKeys(fn (string $value) => [$value => ucfirst(str_replace('_', ' ', $value))])->all();
    }

    private function transactionRow(PaymentTransaction $attempt, bool $verified): array
    {
        $bill = $attempt->rentalBill;

        return ['cells' => [$attempt->transaction_reference, $this->billReference($bill), $attempt->payer?->name ?? 'Unavailable',
            $this->propertyName($bill?->rental), $attempt->currency.' '.$this->bills->money($attempt->amount_minor), ucfirst($attempt->provider),
            PaymentHistoryService::LABELS[$attempt->status] ?? $attempt->status, $verified ? 'Verified credit' : 'No verified credit',
            $attempt->environment === 'sandbox' ? 'Sandbox · Demo' : 'Unsupported or unknown',
            $this->date($attempt->initiated_at), $verified ? $this->date($attempt->paid_at) : '—'],
            'url' => route('admin.payments.transactions.show', $attempt)];
    }

    private function billRows(Collection $records): array
    {
        $rentals = $records->pluck('rental')->filter()->unique('id')->values();
        $rentals = new Collection($rentals->all());
        $rentals->loadMissing(['paymentSchedules', 'payments.verifiedProviderPayment.paymentTransaction']);
        $byId = $rentals->keyBy('id');
        $summaries = [];
        foreach ($rentals as $rental) {
            try {
                $summaries[$rental->id] = $this->bills->summarize($rental);
            } catch (\UnexpectedValueException) {
                $summaries[$rental->id] = null;
            }
        }

        return $records->map(function (RentalPaymentSchedule $bill) use ($byId, $summaries): array {
            $rental = $byId->get($bill->rental_id);
            $row = $summaries[$bill->rental_id]['bills'][$bill->id] ?? null;
            $state = $row ? $this->finance->billState($row, $this->now()) : 'review';

            return ['cells' => [$this->billReference($bill), $rental?->customer?->name ?? 'Unavailable', $this->propertyName($rental),
                '#'.$bill->rental_id, $bill->period_start?->toDateString().' – '.$bill->period_end?->toDateString(), $bill->currency.' '.$bill->amount_due,
                $row ? $bill->currency.' '.$row['confirmed'] : 'Unavailable', $row ? $bill->currency.' '.$row['remaining'] : 'Unavailable',
                $bill->due_date?->toDateString(), ucfirst($bill->status), self::BILL_STATES[$state]],
                'url' => route('admin.payments.bills.show', $bill), 'state' => $state];
        })->all();
    }

    private function balance(RentalPaymentSchedule $bill): ?array
    {
        if (! $bill->rental) {
            return null;
        }
        try {
            $row = $this->bills->summarize($bill->rental)['bills'][$bill->id] ?? null;
        } catch (\UnexpectedValueException) {
            return null;
        }

        return $row ? $row + ['state' => self::BILL_STATES[$this->finance->billState($row, $this->now())]] : null;
    }

    private function reminderRow(PaymentReminderDelivery $delivery): array
    {
        return ['cells' => [$this->billReference($delivery->bill), $delivery->recipient?->name ?? 'Unavailable', ucfirst(str_replace('_', ' ', $delivery->stage)),
            ucfirst($delivery->channel), ucfirst(str_replace('_', ' ', $delivery->status)), $this->date($delivery->created_at),
            $this->date($delivery->send_started_at), $this->date($delivery->accepted_at), $delivery->attempts,
            match ($delivery->status) {
                'failed' => 'Delivery failed','uncertain' => 'Send outcome unconfirmed','gmail_accepted' => 'Provider accepted','in_app_committed' => 'In-app notice committed',default => $delivery->reason_code ? 'See recorded delivery status' : '—'
            }],
            'url' => $delivery->bill ? route('admin.payments.bills.show', $delivery->bill) : null];
    }

    private function propertyName(?Rental $rental): string
    {
        return $rental?->agreement_snapshot['property']['title'] ?? $rental?->property?->title ?? 'Unavailable';
    }

    private function billReference(?RentalPaymentSchedule $bill): string
    {
        return $bill ? $bill->rental_id.'-'.$bill->billing_sequence : 'Unavailable';
    }

    private function date(?CarbonInterface $at): string
    {
        return $at?->copy()->timezone('Asia/Kuala_Lumpur')->format('d M Y, H:i') ?? '—';
    }

    private function perPage(array $filters): int
    {
        return (int) ($filters['per_page'] ?? 10);
    }

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::now('Asia/Kuala_Lumpur');
    }
}
