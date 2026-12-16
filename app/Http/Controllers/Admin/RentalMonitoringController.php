<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\User;
use App\Services\ProfilePhotoService;
use App\Services\RentalBillSummaryService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class RentalMonitoringController extends Controller
{
    private const PERSON = 'id,name,email,phone,role,account_status,email_verified_at,profile_photo_path';

    private const APPLICATION_SORTS = ['newest' => 'Newest submitted', 'oldest' => 'Oldest submitted', 'decided' => 'Recently decided', 'property' => 'Property name'];

    private const TENANCY_SORTS = ['newest' => 'Newest created', 'oldest' => 'Oldest created', 'end_first' => 'Earliest end date', 'end_last' => 'Latest end date', 'rent_low' => 'Lowest agreed rent', 'rent_high' => 'Highest agreed rent'];

    public function applications(Request $request): View
    {
        Gate::authorize('monitorApplications', RentalApplication::class);

        return $this->index($request, false);
    }

    public function tenancies(Request $request): View
    {
        Gate::authorize('monitorTenancies', Rental::class);

        return $this->index($request, true);
    }

    private function index(Request $request, bool $tenancy): View
    {
        $hasRecordedLandlord = ! $tenancy && Schema::hasColumn('rental_applications', 'landlord_profile_id');
        $query = $tenancy ? $this->tenancyQuery() : $this->applicationQuery($hasRecordedLandlord);
        $base = $tenancy ? Rental::query() : RentalApplication::query();
        $counts = (clone $base)->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');
        $statuses = $counts->keys()->merge($tenancy ? ['active', 'awaiting_acceptance'] : ['pending', 'approved', 'rejected', 'cancelled'])->unique()->sort()->values()->all();
        $sorts = $tenancy ? self::TENANCY_SORTS : self::APPLICATION_SORTS;
        $dates = $tenancy ? ['start' => 'start_date', 'end' => 'end_date'] : ['submitted' => 'submitted_at'];
        $operations = $tenancy
            ? ['active' => 'Confirmed active', 'awaiting' => 'Prepared and awaiting acceptance', 'expiring' => 'Ending within 30 days', 'past_end' => 'Active past recorded end date']
            : ['pending' => 'Awaiting landlord decision', 'unprepared' => 'Approved and awaiting agreement preparation'];
        $agreements = ['accepted' => 'Accepted', 'declined' => 'Declined', 'prepared' => 'Prepared', 'unrecorded' => 'Preparation unrecorded'];
        $rules = [
            'q' => ['nullable', 'string', 'max:100'], 'status' => ['nullable', Rule::in($statuses)],
            'sort' => ['nullable', Rule::in(array_keys($sorts))], 'stage' => ['nullable', Rule::in(array_keys($operations))],
            'property_id' => ['nullable', 'integer', 'min:1'], 'tenant_id' => ['nullable', 'integer', 'min:1'],
            'landlord_id' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', Rule::in([10, 25, 50])],
            'page' => ['nullable', 'integer', 'between:1,2147483647'],
        ];
        $rules += $tenancy
            ? ['agreement' => ['nullable', Rule::in(array_keys($agreements))]]
            : ['pricing' => ['nullable', Rule::in(['fixed', 'per_pax'])]];
        foreach ($dates as $key => $column) {
            $rules[$key.'_from'] = ['nullable', 'date_format:Y-m-d'];
            $rules[$key.'_to'] = ['nullable', 'date_format:Y-m-d'];
        }
        $filters = $request->validate($rules);
        $today = CarbonImmutable::today('Asia/Kuala_Lumpur');

        foreach ($dates as $key => $column) {
            $from = $filters[$key.'_from'] ?? null;
            $to = $filters[$key.'_to'] ?? null;
            if ($from && $to && $from > $to) {
                throw ValidationException::withMessages([$key.'_to' => 'Choose an end date on or after the start of the range.']);
            }
            if ($from) {
                $tenancy ? $query->where($column, '>=', $from)
                    : $query->where($column, '>=', CarbonImmutable::parse($from, $today->timezone)->utc());
            }
            if ($to) {
                $tenancy ? $query->where($column, '<', CarbonImmutable::parse($to, $today->timezone)->addDay()->toDateString())
                    : $query->where($column, '<', CarbonImmutable::parse($to, $today->timezone)->addDay()->utc());
            }
        }
        if (($filters['q'] ?? '') !== '') {
            $this->search($query, $filters['q'], $tenancy, $hasRecordedLandlord);
        }
        $query->when($filters['status'] ?? null, fn (Builder $q, string $status) => $q->where('status', $status))
            ->when($filters['stage'] ?? null, fn (Builder $q, string $stage) => $this->operation($q, $stage, $today));
        if (isset($filters['property_id'])) {
            $tenancy ? $query->whereHas('property', fn (Builder $q) => $q->whereKey($filters['property_id']))
                : $query->where('property_id', $filters['property_id']);
        }
        if (isset($filters['tenant_id'])) {
            $tenancy ? $query->where('customer_id', $filters['tenant_id'])
                : $query->whereHas('tenantProfile', fn (Builder $q) => $q->where('user_id', $filters['tenant_id']));
        }
        if (isset($filters['landlord_id'])) {
            $tenancy ? $query->where('landlord_id', $filters['landlord_id'])
                : $query->where(fn (Builder $q) => $this->applicationLandlords($q, fn (Builder $owner) => $owner->whereKey($filters['landlord_id']), $hasRecordedLandlord));
        }
        if ($tenancy) {
            match ($filters['agreement'] ?? null) {
                'accepted' => $query->whereNotNull('customer_accepted_at'),
                'declined' => $query->whereNull('customer_accepted_at')->whereNotNull('declined_at'),
                'prepared' => $query->whereNull('customer_accepted_at')->whereNull('declined_at')->whereNotNull('agreement_created_at'),
                'unrecorded' => $query->whereNull('customer_accepted_at')->whereNull('declined_at')->whereNull('agreement_created_at'),
                default => null,
            };
        } elseif (isset($filters['pricing'])) {
            $query->where('pricing_snapshot->pricing_type', $filters['pricing']);
        }

        $pending = (int) ($counts['pending'] ?? 0);
        $stages = $tenancy ? [] : ['pending' => $pending];
        foreach (array_keys($operations) as $stage) {
            $stages[$stage] ??= $this->operation(clone $base, $stage, $today)->count();
        }
        $summary = $tenancy
            ? ['Total tenancy records' => $counts->sum(), 'Confirmed active' => $stages['active'], 'Agreements awaiting acceptance' => $stages['awaiting'], 'Ending within 30 days' => $stages['expiring']]
            : ['Total applications' => $counts->sum(), 'Pending' => $pending, 'Approved' => $counts['approved'] ?? 0, 'Rejected' => $counts['rejected'] ?? 0];
        $this->sort($query, $tenancy, $filters['sort'] ?? 'newest');
        $records = $query->orderByDesc($tenancy ? 'rentals.id' : 'rental_applications.id')->paginate((int) ($filters['per_page'] ?? 10))->appends($filters);

        return view('admin.rental-monitoring.index', compact('records', 'summary', 'filters', 'sorts', 'statuses', 'dates', 'operations', 'stages', 'agreements', 'tenancy'));
    }

    private function applicationQuery(bool $hasRecordedLandlord, bool $details = false): Builder
    {
        $person = $details ? self::PERSON : 'id,name';

        return RentalApplication::query()->select(['id', 'property_id', 'tenant_profile_id', 'status', 'submitted_at', 'reviewed_at', 'cancelled_at', 'move_in_date', 'duration_months', 'requested_slots', 'pricing_snapshot'])
            ->when($hasRecordedLandlord, fn (Builder $query) => $query->addSelect('landlord_profile_id'),
                fn (Builder $query) => $query->selectRaw('NULL AS landlord_profile_id'))
            ->with(['tenantProfile.user:'.$person, 'recordedLandlord.user:'.$person, 'property:id,title,landlord_profile_id,city,state,property_type,pricing_type,monthly_rent,moderation_hidden_at',
                'property.landlordProfile.user:'.$person, 'rental:id,rental_application_id,landlord_id,status,agreement_created_at,customer_accepted_at,activated_at,declined_at', 'rental.landlord:'.$person]);
    }

    private function tenancyQuery(bool $details = false): Builder
    {
        $person = $details ? self::PERSON : 'id,name';

        return Rental::query()->select(['id', 'rental_application_id', 'property_id', 'landlord_id', 'customer_id', 'status', 'start_date', 'end_date', 'duration_months', 'occupied_slots', 'monthly_rent', 'currency', 'total_contractual_rent', 'agreement_reference', 'agreement_snapshot', 'agreement_created_at', 'customer_accepted_at', 'declined_at', 'activated_at', 'created_at'])
            ->with(['customer:'.$person, 'landlord:'.$person, 'property:id,title,city,state,property_type,pricing_type,monthly_rent,moderation_hidden_at']);
    }

    private function operation(Builder $query, string $stage, CarbonImmutable $today): Builder
    {
        if (in_array($stage, ['active', 'expiring', 'past_end'], true)) {
            $query->where('status', 'active')->whereNotNull('customer_accepted_at')->whereNotNull('activated_at');
        }

        return match ($stage) {
            'pending' => $query->where('status', 'pending'),
            'unprepared' => $query->where('status', 'approved')->whereNull('reservation_released_at')
                ->whereDoesntHave('rental', fn (Builder $rental) => $rental->whereNotNull('agreement_created_at')->orWhere('status', '<>', 'awaiting_acceptance')),
            'awaiting' => $query->where('status', 'awaiting_acceptance')->whereNotNull('agreement_created_at')->whereNull('customer_accepted_at')->whereNull('declined_at'),
            'expiring' => $query->where('end_date', '>=', $today->toDateString())->where('end_date', '<', $today->addDays(31)->toDateString()),
            'past_end' => $query->where('end_date', '<', $today->toDateString()),
            default => $query,
        };
    }

    private function applicationLandlords(Builder $query, callable $condition, bool $hasRecordedLandlord): void
    {
        if ($hasRecordedLandlord) {
            $query->orWhereHas('recordedLandlord.user', $condition);
        }

        $query->orWhere(fn (Builder $q) => $q
            ->when($hasRecordedLandlord, fn (Builder $fallback) => $fallback->whereNull('landlord_profile_id'))
            ->where(function (Builder $fallback) use ($condition): void {
                $fallback->whereHas('rental.landlord', $condition)
                    ->orWhere(fn (Builder $current) => $current->whereDoesntHave('rental', fn (Builder $rental) => $rental->whereNotNull('landlord_id'))
                        ->whereHas('property.landlordProfile.user', $condition));
            }));
    }

    private function search(Builder $query, string $term, bool $tenancy, bool $hasRecordedLandlord): void
    {
        $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $person = fn (Builder $q) => $q->where(fn (Builder $contact) => $contact->whereRaw("name LIKE ? ESCAPE '!'", [$pattern])->orWhereRaw("email LIKE ? ESCAPE '!'", [$pattern]));
        $reference = filter_var(ltrim($term, '#'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $query->where(function (Builder $q) use ($pattern, $reference, $person, $tenancy, $hasRecordedLandlord): void {
            $q->whereHas('property', fn (Builder $property) => $property->whereRaw("title LIKE ? ESCAPE '!'", [$pattern]));
            if ($reference !== false) {
                $q->orWhereKey($reference);
            }
            if ($tenancy) {
                $q->orWhereRaw("agreement_reference LIKE ? ESCAPE '!'", [$pattern])->orWhereHas('customer', $person)->orWhereHas('landlord', $person);
                $grammar = $q->getQuery()->getGrammar();
                foreach (['agreement_snapshot->property->title', 'agreement_snapshot->customer->name', 'agreement_snapshot->landlord->name'] as $field) {
                    $q->orWhereRaw($grammar->wrap($field)." LIKE ? ESCAPE '!'", [$pattern]);
                }
            } else {
                $q->orWhereHas('tenantProfile.user', $person);
                $this->applicationLandlords($q, $person, $hasRecordedLandlord);
            }
        });
    }

    private function sort(Builder $query, bool $tenancy, string $sort): void
    {
        match ($sort) {
            'oldest' => $tenancy ? $query->orderBy('created_at') : $query->orderByRaw('submitted_at IS NULL')->orderBy('submitted_at'),
            'decided' => $query->orderByRaw("CASE WHEN status IN ('approved','rejected') THEN reviewed_at END DESC"),
            'property' => $query->orderBy(Property::query()->select('title')->whereColumn('properties.id', 'rental_applications.property_id')),
            'end_first' => $query->orderByRaw('end_date IS NULL')->orderBy('end_date'),
            'end_last' => $query->orderByDesc('end_date'),
            'rent_low' => $query->orderByRaw('monthly_rent IS NULL')->orderBy('monthly_rent'),
            'rent_high' => $query->orderByDesc('monthly_rent'),
            default => $query->orderByDesc($tenancy ? 'created_at' : 'submitted_at'),
        };
    }

    public function application(int $application, ProfilePhotoService $photos): View
    {
        Gate::authorize('monitorApplications', RentalApplication::class);
        $record = $this->applicationQuery(Schema::hasColumn('rental_applications', 'landlord_profile_id'), true)->with(['property.images' => $this->thumbnail(...)])->findOrFail($application);
        $rental = $record->rental;
        $people = [
            'Tenant' => $this->person($record->tenantProfile?->user, $photos),
            'Landlord' => $this->person($record->recordedLandlord?->user ?? $rental?->landlord ?? $record->property?->landlordProfile?->user, $photos),
        ];
        $timeline = $this->timeline($record, $rental);

        return view('admin.rental-monitoring.show', compact('record', 'rental', 'people', 'timeline') + $this->propertyDetails($record->property) + ['tenancy' => false]);
    }

    public function tenancy(int $tenancy, ProfilePhotoService $photos, RentalBillSummaryService $bills): View
    {
        Gate::authorize('monitorTenancies', Rental::class);
        $record = $this->tenancyQuery(true)->with(['property.images' => $this->thumbnail(...), 'rentalApplication:id,status,submitted_at,reviewed_at,cancelled_at'])->findOrFail($tenancy);
        $people = ['Tenant' => $this->person($record->customer, $photos), 'Landlord' => $this->person($record->landlord, $photos)];
        $timeline = $this->timeline($record->rentalApplication, $record);
        $today = CarbonImmutable::today('Asia/Kuala_Lumpur');
        try {
            $summary = $bills->summarize($record);
        } catch (\UnexpectedValueException) {
            $summary = null;
        }
        $outstanding = collect($summary['bills'] ?? [])->where('payable', true);
        $overdue = $outstanding->filter(fn (array $row) => $row['bill']->due_date->toDateString() < $today->toDateString())->count();
        $upcoming = collect($summary['bills'] ?? [])->filter(fn (array $row) => $row['eligible'] && $row['future'] && $bills->cents($row['remaining']) > 0)->count();
        $issues = collect($summary['bills'] ?? [])->contains(fn (array $row) => $row['bill']->status === 'paid' && $bills->cents($row['remaining']) > 0);
        $days = $record->end_date ? (int) $today->diffInDays(CarbonImmutable::parse($record->end_date->toDateString(), $today->timezone)) : null;

        return view('admin.rental-monitoring.show', compact('record', 'people', 'timeline', 'summary', 'outstanding', 'overdue', 'upcoming', 'issues', 'days') + $this->propertyDetails($record->property) + ['tenancy' => true]);
    }

    private function thumbnail(HasMany $images): void
    {
        $images->orderByDesc('is_cover')->orderBy('sort_order')->orderBy('id')->limit(1);
    }

    private function propertyDetails(?Property $property): array
    {
        return ['property' => $property, 'discoverable' => $property !== null && Property::publiclyListed()->whereKey($property->id)->exists()];
    }

    private function person(?User $person, ProfilePhotoService $photos): array
    {
        $canView = $person && Gate::allows('view', $person);

        return [
            'user' => $canView ? $person : null,
            'url' => $canView ? route('admin.users.show', $person) : null,
            'avatar' => $canView && $photos->ownedPath($person->id, $person->profile_photo_path) ? route('admin.users.avatar', $person) : null,
        ];
    }

    private function timeline(?RentalApplication $application, ?Rental $rental): array
    {
        return collect([
            'Application submitted' => $application?->submitted_at,
            'Application approved' => $application?->status === 'approved' ? $application->reviewed_at : null,
            'Application rejected' => $application?->status === 'rejected' ? $application->reviewed_at : null,
            'Application cancelled' => $application?->status === 'cancelled' ? $application->cancelled_at : null,
            'Agreement prepared' => $rental?->agreement_created_at,
            'Agreement accepted' => $rental?->customer_accepted_at,
            'Agreement declined' => $rental?->declined_at,
            'Tenancy activated' => $rental?->activated_at,
        ])->filter()->sortBy(fn ($at) => $at->getTimestamp())->all();
    }
}
