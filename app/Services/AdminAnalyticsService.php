<?php

namespace App\Services;

use App\Models\LiveabilityScore;
use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\RentalPaymentSchedule;
use App\Models\TenancyTermination;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AdminAnalyticsService
{
    public const REPORTS = [
        'marketplace' => 'Overall Marketplace Report', 'users' => 'User Analytics Report', 'properties' => 'Property Analytics Report',
        'applications' => 'Rental Application Report', 'tenancies' => 'Tenancy Report', 'financial' => 'Financial Summary Report',
    ];

    public function __construct(private AdminDashboardService $dashboard, private AdminFinancialOverviewService $finance, private RentalBillSummaryService $bills) {}

    public function sections(string $type, AnalyticsPeriod $period): array
    {
        $types = match ($type) {
            'rentals' => ['applications', 'tenancies'],
            'marketplace' => ['users', 'properties', 'applications', 'tenancies', 'financial'],
            default => [$type],
        };
        $sections = [];
        foreach ($types as $section) {
            $sections[$section] = match ($section) {
                'users' => $this->users($period),
                'properties' => $this->properties($period),
                'applications' => $this->applications($period),
                'tenancies' => $this->tenancies($period),
                'financial' => $this->financial($period),
            };
            if ($type === 'marketplace') {
                $sections[$section] = array_intersect_key($sections[$section], array_flip([
                    'Selected period', 'Selected period (Sandbox)', 'Current snapshot', 'Current rental capacity', 'Comparison', 'Finalized terminations in selected period',
                ]));
            }
        }

        return $sections;
    }

    private function users(AnalyticsPeriod $period): array
    {
        $base = User::marketplaceAccounts();
        $activity = $period->apply(clone $base, 'created_at');
        $roles = $this->distribution($activity, 'role');
        $verified = (clone $base)->whereNotNull('email_verified_at')->count();
        $total = (clone $base)->count();
        $verifiedPayments = $period->apply($this->finance->verifiedPayments(), 'paid_at');
        $trends = [];
        foreach (User::MARKETPLACE_ROLES as $role) {
            $trends[ucfirst($role).' registrations'] = $this->trend((clone $activity)->where('role', $role), 'created_at', $period);
        }

        return [
            'Selected period' => ['New registrations' => array_sum($roles), 'New tenants' => $roles['tenant'] ?? 0, 'New landlords' => $roles['landlord'] ?? 0,
                'Tenants submitting applications' => $period->apply(RentalApplication::query(), 'submitted_at')->distinct()->count('tenant_profile_id'),
                'Landlords creating listings' => $period->apply(Property::query(), 'created_at')->distinct()->count('landlord_profile_id'),
                'Tenants with verified Sandbox credits' => $verifiedPayments->distinct()->count('payer_id')],
            'Current snapshot' => ['Marketplace users' => $total, 'Verified email' => $verified, 'Unverified email' => $total - $verified,
                'Suspended accounts' => (clone $base)->where('account_status', 'suspended')->count()],
            'Current roles' => $this->distribution($base, 'role'),
            ...$trends,
            'Comparison' => $this->comparison(array_sum($roles), $period, fn (AnalyticsPeriod $previous) => $previous->apply(User::marketplaceAccounts(), 'created_at')->count()),
        ];
    }

    private function properties(AnalyticsPeriod $period): array
    {
        $base = Property::query();
        $new = $period->apply(clone $base, 'created_at');
        $count = (clone $base)->count();
        $discoverable = Property::publiclyListed()->count();
        $occupancy = $this->dashboard->capacitySnapshot();
        $validCapacity = (int) $occupancy->invalid_count === 0;
        $scores = LiveabilityScore::query()->join('properties', 'properties.id', '=', 'liveability_scores.property_id')
            ->where('calculation_version', LiveabilityScoreService::VERSION)->whereNotNull('calculated_at')
            ->whereColumn('overall_score', 'properties.liveability_score')->whereBetween('overall_score', [0, 100])
            ->whereBetween('properties.latitude', [-90, 90])->whereBetween('properties.longitude', [-180, 180]);
        $score = (clone $scores)->selectRaw('COUNT(*) AS total, AVG(overall_score) AS average, MIN(overall_score) AS low, MAX(overall_score) AS high')->first();
        $bands = [];
        foreach ([[0, 40], [40, 60], [60, 80], [80, 101]] as [$start, $end]) {
            $bands[$start.'–'.($end - 1)] = (clone $scores)->where('overall_score', '>=', $start)->where('overall_score', '<', $end)->count();
        }
        $categories = [];
        foreach (LiveabilityScoreService::COLUMNS as $category => $column) {
            $categories[ucfirst($category)] = $this->decimal((clone $scores)->whereBetween($column, [0, 100])->avg($column));
        }
        $prices = [];
        $byType = [];
        foreach (['fixed' => 'Fixed MYR/month', 'per_pax' => 'Per person MYR/month'] as $type => $label) {
            $query = (clone $base)->where('pricing_type', $type)->where('monthly_rent', '>', 0);
            $price = (clone $query)->selectRaw('COUNT(*) AS total, AVG(monthly_rent) AS average, MIN(monthly_rent) AS low, MAX(monthly_rent) AS high')->first();
            foreach (['average', 'low', 'high'] as $metric) {
                $prices[$label.' '.$metric] = $this->decimal($price->{$metric});
            }
            foreach ($query->selectRaw('property_type, AVG(monthly_rent) AS average')->groupBy('property_type')->orderBy('property_type')->get() as $row) {
                $byType[$label.' · '.$row->property_type] = $this->decimal($row->average);
            }
        }
        $created = (clone $new)->count();

        return [
            'Selected period' => ['New properties' => $created],
            'Current snapshot' => ['Property records' => $count, 'Landlord-published (active or full)' => (clone $base)->whereIn('status', Property::OCCUPANCY_STATUSES)->count(),
                'Discoverable listings' => $discoverable, 'Unavailable for discovery' => $count - $discoverable,
                'Hidden by administrator' => (clone $base)->whereNotNull('moderation_hidden_at')->count()],
            'Property creation trend' => $this->trend($new, 'created_at', $period),
            'Current property types' => $this->distribution($base, 'property_type'),
            'Current furnishing' => $this->distribution($base, 'furnishing'),
            'Current pricing types' => $this->distribution($base, 'pricing_type'),
            'Current rental price range' => $prices, 'Average rental price by type' => $byType,
            'Current Liveability Scores' => ['Comparable scores' => (int) $score->total, 'Unavailable or incomparable' => $count - (int) $score->total,
                'Average score' => $this->decimal($score->average), 'Lowest score' => $this->decimal($score->low), 'Highest score' => $this->decimal($score->high)],
            'Liveability Score bands' => $bands, 'Recorded category averages' => $categories,
            'Current rental capacity' => ['Total slots' => $validCapacity ? (int) $occupancy->total : null,
                'Occupied slots' => $validCapacity ? (int) $occupancy->occupied : null, 'Reserved slots' => $validCapacity ? (int) $occupancy->reserved : null,
                'Available slots' => $validCapacity ? (int) ($occupancy->total - $occupancy->occupied - $occupancy->reserved) : null,
                'Occupancy rate (%)' => $validCapacity ? $this->rate($occupancy->occupied, $occupancy->total) : null,
                'Reservation rate (%)' => $validCapacity ? $this->rate($occupancy->reserved, $occupancy->total) : null],
            'Comparison' => $this->comparison($created, $period, fn (AnalyticsPeriod $previous) => $previous->apply(Property::query(), 'created_at')->count()),
        ];
    }

    private function applications(AnalyticsPeriod $period): array
    {
        $cohort = $period->apply(RentalApplication::query(), 'submitted_at');
        $decisions = $period->apply(RentalApplication::whereIn('status', ['approved', 'rejected']), 'reviewed_at');
        $counts = $this->distribution($decisions, 'status');
        $submitted = (clone $cohort)->count();
        $processing = (clone $decisions)->whereNotNull('submitted_at')->whereColumn('reviewed_at', '>=', 'submitted_at');
        $seconds = DB::connection()->getDriverName() === 'sqlite' ? '(unixepoch(reviewed_at) - unixepoch(submitted_at))' : 'TIMESTAMPDIFF(SECOND, submitted_at, reviewed_at)';
        $time = $processing->selectRaw("COUNT(*) AS total, AVG($seconds) AS average")->first();
        $approved = (clone $cohort)->where('status', 'approved')->whereNotNull('reviewed_at');
        $prepared = (clone $approved)->whereHas('rental', fn (Builder $rental) => $rental->whereNotNull('agreement_created_at'));
        $accepted = (clone $prepared)->whereHas('rental', fn (Builder $rental) => $rental->whereNotNull('customer_accepted_at'));
        $activated = (clone $accepted)->whereHas('rental', fn (Builder $rental) => $rental->whereNotNull('activated_at'))->count();
        $propertyCohort = (clone $cohort)->join('properties', 'properties.id', '=', 'rental_applications.property_id');

        return [
            'Selected period' => ['Applications submitted' => $submitted, 'Decisions recorded' => array_sum($counts),
                'Approval rate among decided (%)' => $this->rate($counts['approved'] ?? 0, array_sum($counts)),
                'Decisions with usable timestamps' => (int) $time->total, 'Average decision time (hours)' => $time->average === null ? null : round($time->average / 3600, 2)],
            'Recorded decisions' => $counts, 'Current application statuses' => $this->distribution(RentalApplication::query(), 'status'),
            'Submission trend' => $this->trend($cohort, 'submitted_at', $period),
            'Submission cohort by current property type' => $this->distribution($propertyCohort, 'properties.property_type'),
            'Submission cohort by current state' => $this->distribution($propertyCohort, 'properties.state'),
            'Submission cohort progress to date' => ['Submitted' => $submitted, 'Approved' => $approved->count(), 'Prepared agreement' => $prepared->count(),
                'Accepted agreement' => $accepted->count(), 'Activated tenancy' => $activated],
            'Cohort conversion' => ['Activated share (%)' => $this->rate($activated, $submitted)],
            'Comparison' => $this->comparison($submitted, $period, fn (AnalyticsPeriod $previous) => $previous->apply(RentalApplication::query(), 'submitted_at')->count()),
        ];
    }

    private function tenancies(AnalyticsPeriod $period): array
    {
        $accepted = Rental::whereNotNull('customer_accepted_at')->whereNotNull('activated_at');
        $active = (clone $accepted)->where('status', 'active');
        $activated = $period->apply(clone $accepted, 'activated_at');
        $count = (clone $activated)->count();
        $terms = (clone $activated)->where('currency', 'MYR')->where('monthly_rent', '>', 0);
        $today = $period->now->toDateString();
        $terminations = [];
        if (Schema::hasTable('tenancy_terminations')) {
            $completed = $period->apply(TenancyTermination::where('status', 'completed'), 'finalized_at');
            $terminationTypes = $this->distribution(clone $completed, 'type');
            $terminationFees = $terminationBalances = 0;
            foreach ((clone $completed)->select(['id', 'settlement'])->lazyById(100) as $record) {
                $terminationFees += (int) ($record->settlement['penalty_minor'] ?? 0);
                $terminationBalances += (int) ($record->settlement['remaining_minor'] ?? 0);
            }
            $terminations['Finalized terminations in selected period'] = [
                'Completed terminations' => array_sum($terminationTypes),
                'Normal expiry' => $terminationTypes['expiry'] ?? 0,
                'Early termination' => array_sum($terminationTypes) - ($terminationTypes['expiry'] ?? 0),
                'Occupied slots released' => (int) (clone $completed)->sum('released_slots'),
                'Assessed fees at finalization (MYR)' => $this->bills->money($terminationFees),
                'Balances at finalization (MYR)' => $this->bills->money($terminationBalances),
            ];
        }

        return [
            'Selected period' => ['Newly activated' => $count, 'Average recorded duration (months)' => $this->decimal((clone $activated)->where('duration_months', '>', 0)->avg('duration_months')),
                'Agreed monthly rent sample (MYR)' => (clone $terms)->count(), 'Average agreed monthly rent (MYR per tenancy)' => $this->decimal($terms->avg('monthly_rent'))],
            'Current snapshot' => ['Confirmed active' => (clone $active)->count(),
                'Prepared and awaiting acceptance' => Rental::where('status', 'awaiting_acceptance')->whereNotNull('agreement_created_at')->whereNull('customer_accepted_at')->whereNull('declined_at')->count(),
                'Active ending within 30 days' => (clone $active)->where('end_date', '>=', $today)->where('end_date', '<', $period->now->addDays(31)->toDateString())->count(),
                'Active past recorded end' => (clone $active)->where('end_date', '<', $today)->count()],
            'Current tenancy statuses' => $this->distribution(Rental::query(), 'status'),
            'Activation trend' => $this->trend($activated, 'activated_at', $period),
            'Comparison' => $this->comparison($count, $period, fn (AnalyticsPeriod $previous) => $previous->apply(clone $accepted, 'activated_at')->count()),
        ] + $terminations;
    }

    private function financial(AnalyticsPeriod $period): array
    {
        $data = $this->finance->build($period->start, $period->end, $period->now);
        $totals = $data['totals'];
        $balance = $data['obligations'];
        $money = fn (int $minor): string => $this->bills->money($minor);
        $chart = $data['chart'];
        $payments = array_combine($chart['keys'], array_map($money, $chart['payments']));
        $fees = array_combine($chart['keys'], array_map(fn (?int $fee) => $fee === null ? null : $money($fee), $chart['fees']));
        $cohort = RentalPaymentSchedule::query()->where('currency', 'MYR')->where('status', '<>', 'cancelled')
            ->where('amount_due', '>', 0)->inAcceptedTenancyPeriod();
        if ($period->start) {
            $cohort->where('due_date', '>=', $period->start->toDateString());
        }
        $cohort->where('due_date', '<', $period->end->addDay()->toDateString());
        $billed = (int) (clone $cohort)->selectRaw('COALESCE(SUM(ROUND(amount_due * 100)), 0) AS minor')->value('minor');
        $credited = (int) $this->finance->verifiedPayments()->whereIn('rental_bill_id', $cohort->select('id'))
            ->where('paid_at', '<=', $period->now->utc())->sum('amount_minor');

        return [
            'Selected period (Sandbox)' => ['Verified payment volume (MYR)' => $money($totals['gross']), 'Verified transactions' => $totals['count'],
                'Recorded service fees (MYR)' => $totals['missing_allocations'] ? null : $money($totals['fees']),
                'Expected landlord allocation (MYR)' => $totals['missing_allocations'] ? null : $money($totals['allocation']),
                'Missing or inconsistent allocations' => $totals['missing_allocations']],
            'Current snapshot' => ['Outstanding balance (MYR)' => $balance['inconsistent'] ? null : $money($balance['outstanding']),
                'Overdue balance (MYR)' => $balance['inconsistent'] ? null : $money($balance['overdue_amount']),
                'Unresolved attempts' => $data['unresolved'], 'Failed attempts' => $data['statuses']['failed'] ?? 0,
                'Unsupported payment environments' => $data['unsupported_environment_count'], 'Bills requiring review' => $balance['inconsistent']],
            'Current attempt statuses' => $data['statuses'],
            'Current bill states' => ['Fully credited' => $balance['paid'], 'Currently outstanding' => $balance['outstanding_count'],
                'Of which overdue' => $balance['overdue'], 'All recorded bills' => $balance['total']],
            'Due-date cohort collection (Sandbox)' => ['Eligible billed (MYR)' => $money($billed), 'Verified credits to date (MYR)' => $money($credited),
                'Verified collection (%)' => $this->rate($credited, $billed)],
            'Verified payment trend (MYR)' => $payments, 'Recorded fee trend (MYR)' => $fees,
            'Comparison' => $this->comparison($totals['gross'], $period, fn (AnalyticsPeriod $previous) => (int) $previous->apply($this->finance->verifiedPayments(), 'paid_at')->sum('amount_minor'), true),
        ];
    }

    private function distribution(Builder $query, string $column): array
    {
        return (clone $query)->selectRaw("$column AS group_key, COUNT(*) AS total")->groupBy($column)->orderBy($column)
            ->pluck('total', 'group_key')->map(fn ($total) => (int) $total)->all();
    }

    private function trend(Builder $query, string $column, AnalyticsPeriod $period): array
    {
        $daily = $period->start && $period->start->diffInDays($period->end) <= 31;
        $first = $period->start ?? (($earliest = (clone $query)->min($column)) ? CarbonImmutable::parse($earliest, 'UTC')->timezone($period->now->timezone) : $period->end);
        $format = $daily ? 'Y-m-d' : 'Y-m';
        $buckets = [];
        for ($date = $daily ? $first->startOfDay() : $first->startOfMonth(); $date <= $period->end; $date = $daily ? $date->addDay() : $date->addMonth()) {
            $buckets[$date->format($format)] = 0;
        }
        foreach ((clone $query)->select(['id', $column])->lazyById(250) as $record) {
            $bucket = $record->{$column}->copy()->timezone($period->now->timezone)->format($format);
            $buckets[$bucket]++;
        }

        return $buckets;
    }

    private function comparison(int $current, AnalyticsPeriod $period, callable $aggregate, bool $money = false): array
    {
        $previous = $period->previous();
        if (! $previous) {
            return ['Previous period' => 'Unavailable for all-time reporting'];
        }
        $prior = $aggregate($previous);

        return ['Previous period (MYT)' => $previous->start->format('Y-m-d H:i:s').' to '.$previous->end->format('Y-m-d H:i:s'),
            $money ? 'Previous verified volume (MYR)' : 'Previous count' => $money ? $this->bills->money($prior) : $prior,
            'Change (%)' => $prior === 0 ? ($current > 0 ? 'New activity' : 'Unavailable') : round(100 * ($current - $prior) / $prior, 2)];
    }

    private function rate(int $numerator, int $denominator): ?float
    {
        return $denominator > 0 ? round(100 * $numerator / $denominator, 2) : null;
    }

    private function decimal(mixed $value): ?float
    {
        return $value === null ? null : round((float) $value, 2);
    }
}
