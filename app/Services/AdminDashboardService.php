<?php

namespace App\Services;

use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class AdminDashboardService
{
    public const RANGES = ['7d' => 'Last 7 days', '30d' => 'Last 30 days', 'month' => 'This month', 'year' => 'This year', 'all' => 'All time'];

    public function build(string $range): array
    {
        if (! array_key_exists($range, self::RANGES)) {
            throw new \InvalidArgumentException('Unsupported dashboard period.');
        }
        $now = CarbonImmutable::now('Asia/Kuala_Lumpur');
        $start = match ($range) {
            '7d' => $now->startOfDay()->subDays(6), '30d' => $now->startOfDay()->subDays(29), 'month' => $now->startOfMonth(), 'year' => $now->startOfYear(), default => null
        };
        $boundary = $start?->timezone(config('app.timezone'));
        $userCounts = User::whereIn('role', User::MARKETPLACE_ROLES)->selectRaw('role, COUNT(*) as total, SUM(CASE WHEN email_verified_at IS NOT NULL THEN 1 ELSE 0 END) as verified')->groupBy('role')->get();
        $users = $userCounts->pluck('total', 'role')->all();
        $periodUsers = User::whereIn('role', User::MARKETPLACE_ROLES)->when($boundary, fn ($q) => $q->where('created_at', '>=', $boundary))->where('created_at', '<=', $now->timezone(config('app.timezone')));
        $newUsersByRole = (clone $periodUsers)->selectRaw('role, COUNT(*) as total')->groupBy('role')->pluck('total', 'role')->all();
        $verifiedUsers = (int) $userCounts->sum('verified');
        $properties = Property::query()->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status')->all();
        $aggregates = $this->capacitySnapshot();
        $total = (int) $aggregates->total;
        $occupied = (int) $aggregates->occupied;
        $reserved = (int) $aggregates->reserved;
        $capacityReliable = (int) $aggregates->invalid_count === 0;
        $applications = RentalApplication::selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status')->all();
        $tenancies = Rental::selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status')->all();
        $activeTenancies = Rental::where('status', 'active')->whereNotNull('customer_accepted_at')->whereNotNull('activated_at')->count();
        $agreements = ['accepted' => Rental::whereNotNull('customer_accepted_at')->count(), 'awaiting' => (int) ($tenancies['awaiting_acceptance'] ?? 0), 'declined' => (int) ($tenancies['declined'] ?? 0)];
        $periodActivity = [];
        foreach (['properties_created' => Property::query(), 'applications_created' => RentalApplication::query()] as $key => $activity) {
            $periodActivity[$key] = $activity->when($boundary, fn ($q) => $q->where('created_at', '>=', $boundary))->where('created_at', '<=', $now->timezone(config('app.timezone')))->count();
        }
        $finance = app(AdminFinancialOverviewService::class)->build($start, $now);
        $financial = $finance['totals'];
        $paymentTrend = array_column($finance['monthly'], 'payments');
        $feeTrend = array_column($finance['monthly'], 'fees');
        $paymentTrend = array_combine(array_keys($finance['monthly']), $paymentTrend);
        $feeTrend = array_combine(array_keys($finance['monthly']), $feeTrend);
        $bills = app(RentalBillSummaryService::class);
        $outstanding = $finance['obligations']['outstanding'];
        $overdue = $finance['obligations']['overdue'];
        $trendStart = ($start ?? $now->startOfMonth()->subMonths(11))->startOfMonth();
        $trend = [];
        for ($date = $trendStart; $date <= $now; $date = $date->addMonth()) {
            $trend[$date->format('Y-m')] = ['registrations' => 0, 'payments' => $paymentTrend[$date->format('Y-m')] ?? 0, 'fees' => $feeTrend[$date->format('Y-m')] ?? 0];
        }
        $registrationCounts = [];
        $daily = in_array($range, ['7d', '30d', 'month'], true);
        $registrationStart = $start;
        foreach ((clone $periodUsers)->select(['id', 'role', 'created_at'])->lazyById(200) as $user) {
            $registeredAt = $user->created_at->toImmutable()->timezone('Asia/Kuala_Lumpur');
            if ($registrationStart === null || $registeredAt < $registrationStart) {
                $registrationStart = $registeredAt;
            }
            $bucket = $registeredAt->format($daily ? 'Y-m-d' : 'Y-m');
            $registrationCounts[$bucket][$user->role] = ($registrationCounts[$bucket][$user->role] ?? 0) + 1;
            $key = $user->created_at->timezone('Asia/Kuala_Lumpur')->format('Y-m');
            if (isset($trend[$key])) {
                $trend[$key]['registrations']++;
            }
        }
        $registrationChart = ['interval' => $daily ? 'daily' : 'monthly', 'labels' => [], 'keys' => [], 'datasets' => [
            ['label' => 'Tenants', 'data' => [], 'color' => '#1a535c'],
            ['label' => 'Landlords', 'data' => [], 'color' => '#4ecdc4'],
        ]];
        $firstPeriod = $registrationStart ?? $now;
        for ($date = $daily ? $firstPeriod->startOfDay() : $firstPeriod->startOfMonth(); $date <= $now; $date = $daily ? $date->addDay() : $date->addMonth()) {
            $key = $date->format($daily ? 'Y-m-d' : 'Y-m');
            $registrationChart['keys'][] = $key;
            $registrationChart['labels'][] = $date->format($daily ? 'd M' : 'M Y');
            foreach (User::MARKETPLACE_ROLES as $index => $role) {
                $registrationChart['datasets'][$index]['data'][] = $registrationCounts[$key][$role] ?? 0;
            }
        }
        $charts = [
            'registrations' => $registrationChart,
            'users' => ['labels' => ['Tenants', 'Landlords'], 'values' => [(int) ($users[User::ROLE_TENANT] ?? 0), (int) ($users[User::ROLE_LANDLORD] ?? 0)], 'colors' => ['#1a535c', '#4ecdc4']],
            'occupancy' => ['available' => $capacityReliable, 'labels' => ['Occupied Slots', 'Reserved Slots', 'Available Slots'], 'values' => $capacityReliable ? [$occupied, $reserved, $total - $occupied - $reserved] : [], 'colors' => ['#1a535c', '#ffe66d', '#cde7df']],
            'applications' => ['labels' => array_map(fn (string $status): string => ucfirst(str_replace('_', ' ', $status)), array_keys($applications)), 'values' => array_map('intval', array_values($applications)),
                'colors' => array_map(fn (string $status): string => match ($status) {
                    'pending' => '#ffe66d', 'approved' => '#4ecdc4', 'rejected' => '#ff6b6b', default => '#7a9697'
                }, array_keys($applications))],
        ];
        $recent = app(AdminRecentActivityService::class)->latest($now);

        return ['charts' => $charts, 'range' => $range, 'users' => $users, 'newUsers' => array_sum($newUsersByRole), 'properties' => $properties, 'availableListings' => (int) $aggregates->available_listings,
            'activeListings' => (int) $aggregates->active_listings, 'fullListings' => (int) $aggregates->fully_occupied,
            'slots' => compact('total', 'occupied', 'reserved'), 'capacityReliable' => $capacityReliable,
            'marketplaceUsers' => array_sum($users), 'newUsersByRole' => $newUsersByRole, 'verifiedUsers' => $verifiedUsers, 'unverifiedUsers' => array_sum($users) - $verifiedUsers,
            'activeTenancies' => $activeTenancies, 'agreements' => $agreements, 'periodActivity' => $periodActivity,
            'fullyReservedListings' => (int) $aggregates->fully_reserved, 'capacityIssues' => ['invalid' => (int) $aggregates->invalid_count, 'projection_drift' => (int) $aggregates->drift_count],
            'incompleteActiveTenancies' => (int) ($tenancies['active'] ?? 0) - $activeTenancies, 'occupancy' => $capacityReliable ? ($total > 0 ? round(100 * $occupied / $total, 1) : 0) : null, 'applications' => $applications, 'tenancies' => $tenancies,
            'financialOverview' => $finance, 'financial' => $financial, 'outstanding' => $bills->money($outstanding), 'overdue' => $overdue, 'trend' => $trend, 'money' => $bills,
            'pending' => $finance['unresolved'], 'failed' => (int) ($finance['statuses']['failed'] ?? 0),
            'recent' => $recent];
    }

    public function capacitySnapshot(): object
    {
        $eligible = Property::whereIn('status', Property::OCCUPANCY_STATUSES)->whereHas('landlordProfile.user', fn ($q) => $q->where('role', User::ROLE_LANDLORD)->where('account_status', 'active')->whereNotNull('email_verified_at'));
        $projectionCapacity = app(SlotAvailabilityService::class)->withOccupancyDiagnostics(clone $eligible)->toBase();
        $capacity = DB::query()->fromSub($projectionCapacity, 'capacity');
        $capacityFields = 'COALESCE(actual_occupied,0)';
        $reservedFields = 'COALESCE(actual_reserved,0)';
        $invalid = "invalid_occupied = 1 OR invalid_reservations = 1 OR total_slots < 1 OR $capacityFields < 0 OR $reservedFields < 0 OR total_slots < $capacityFields + $reservedFields";

        return (clone $capacity)->selectRaw("COALESCE(SUM(total_slots),0) as total, COALESCE(SUM($capacityFields),0) as occupied, COALESCE(SUM($reservedFields),0) as reserved,
            COALESCE(SUM(CASE WHEN $invalid THEN 1 ELSE 0 END),0) as invalid_count,
            COALESCE(SUM(CASE WHEN occupied_slots <> $capacityFields OR reserved_slots <> $reservedFields THEN 1 ELSE 0 END),0) as drift_count,
            COALESCE(SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END),0) as active_listings,
            COALESCE(SUM(CASE WHEN NOT ($invalid) AND $capacityFields = total_slots THEN 1 ELSE 0 END),0) as fully_occupied,
            COALESCE(SUM(CASE WHEN NOT ($invalid) AND $capacityFields < total_slots AND $capacityFields + $reservedFields = total_slots THEN 1 ELSE 0 END),0) as fully_reserved,
            COALESCE(SUM(CASE WHEN NOT ($invalid) AND moderation_hidden_at IS NULL AND status = 'active' AND total_slots > $capacityFields + $reservedFields THEN 1 ELSE 0 END),0) as available_listings")->first();
    }
}
