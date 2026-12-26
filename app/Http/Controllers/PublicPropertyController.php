<?php

namespace App\Http\Controllers;

use App\Http\Requests\BrowsePropertiesRequest;
use App\Models\Property;
use App\Services\LiveabilityScoreService;
use App\Services\PropertyMatchingService;
use App\Services\PropertyMatchPaginator;
use App\Services\PropertyViewTracker;
use App\Services\RentalPricingService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PublicPropertyController extends Controller
{
    public function index(BrowsePropertiesRequest $request, PropertyMatchingService $matching, PropertyMatchPaginator $matchPaginator, LiveabilityScoreService $scores): View
    {
        $filters = array_filter($request->validated(), fn (mixed $value): bool => $value !== null && $value !== '');
        $query = Property::publiclyListed()->with(['rules', 'liveabilityScoreRecord', 'officialNearbyFacilities:id,property_id,category,google_place_id,distance_meters',
            'images' => fn (HasMany $images): HasMany => $images->orderByDesc('is_cover')->orderBy('sort_order')->orderBy('id')])
            ->withExists(['liveabilityScoreRecord as has_current_liveability' => fn (Builder $record): Builder => $record
                ->where('calculation_version', LiveabilityScoreService::VERSION)->whereNotNull('calculated_at')->whereNotNull('overall_score')
                ->whereColumn('overall_score', 'properties.liveability_score')->whereNotNull('properties.latitude')->whereNotNull('properties.longitude')]);
        $mandatory = array_intersect_key($filters, array_flip(['q', 'property_type', 'available_only']));
        $this->filter($query, ($filters['preference_mode'] ?? 'match') === 'strict' ? $filters : $mandatory);
        $selectedPreferences = $request->matchingPreferences();
        $requestedSort = $filters['sort'] ?? null;
        $sort = $requestedSort ?? ($selectedPreferences === [] ? 'newest' : 'best_match');
        if ($sort === 'best_match' && $selectedPreferences === []) {
            $sort = 'newest';
        }
        if ($sort === 'best_match') {
            $properties = $matchPaginator->paginate($query, $selectedPreferences);
        } else {
            match ($sort) {
                'rent_asc' => $query->orderByRaw(RentalPricingService::MONTHLY_SQL.' ASC', [(int) ($filters['occupants'] ?? 1)])->orderByDesc('id'),
                'rent_desc' => $query->orderByRaw(RentalPricingService::MONTHLY_SQL.' DESC', [(int) ($filters['occupants'] ?? 1)])->orderByDesc('id'),
                'score_desc' => $query->orderByDesc('has_current_liveability')->orderByDesc('liveability_score')->orderByDesc('id'),
                default => $query->orderByDesc('created_at')->orderByDesc('id'),
            };
            $properties = $query->paginate(9);
        }
        $properties->appends($filters + ['sort' => $sort]);
        $selectedSort = $requestedSort ?? ($selectedPreferences === [] ? '' : 'best_match');
        $matches = $properties->getCollection()->mapWithKeys(fn (Property $property): array => [$property->id => $matching->match($property, $selectedPreferences)])->all();
        $liveabilities = $properties->getCollection()->mapWithKeys(fn (Property $property): array => [$property->id => $scores->summary($property)])->all();
        $old = $request->session()->getOldInput('property_filters', []);
        $formFilters = array_replace($filters, is_array($old)
            ? array_intersect_key(array_filter($old, is_scalar(...)), array_flip(array_keys($request->rules()))) : []);

        return view('properties.index', ['properties' => $properties, 'matches' => $matches, 'liveabilities' => $liveabilities, 'filters' => $filters, 'formFilters' => $formFilters, 'types' => Property::TYPES,
            'selectedSort' => $selectedSort, 'sorts' => BrowsePropertiesRequest::SORTS, 'preferences' => BrowsePropertiesRequest::PREFERENCES]);
    }

    public function show(BrowsePropertiesRequest $request, Property $property, PropertyViewTracker $tracker, PropertyMatchingService $matching, LiveabilityScoreService $scores): View
    {
        $property = $tracker->record($request, $property);
        $property->load(['rules', 'images' => fn (HasMany $images): HasMany => $images->orderByDesc('is_cover')->orderBy('sort_order')->orderBy('id'),
            'nearbyFacilities' => fn (HasMany $facilities): HasMany => $facilities->whereNull('google_place_id')->orderBy('category')->orderBy('id'),
            'landlordProfile:id,user_id', 'landlordProfile.user:id,name', 'liveabilityScoreRecord', 'officialNearbyFacilities:id,property_id,category,google_place_id,distance_meters']);

        $filters = array_filter($request->validated(), fn (mixed $value): bool => $value !== null && $value !== '');
        $matchResult = $matching->match($property, $request->matchingPreferences());
        $liveability = $scores->summary($property);

        $latestApplication = null;
        $hasActiveApplication = false;
        if ($request->user()?->role === 'tenant') {
            $applications = $property->rentalApplications()->whereHas('tenantProfile', fn (Builder $profile): Builder => $profile->where('user_id', $request->user()->id));
            $latestApplication = (clone $applications)->latest('id')->first();
            $hasActiveApplication = $applications->whereNull('reservation_released_at')->whereNotIn('status', ['rejected', 'cancelled', 'expired', 'withdrawn'])->exists();
        }

        return view('properties.show', compact('property', 'filters', 'matchResult', 'liveability', 'latestApplication', 'hasActiveApplication'));
    }

    public function apply(Request $request, Property $property): View|RedirectResponse
    {
        if ($property->status === 'full' && ! $property->isModerationHidden()) {
            $application = $request->user()->tenantProfile?->rentalApplications()
                ->where('property_id', $property->id)
                ->where('status', 'approved')
                ->latest('id')->first();

            if ($application) {
                return redirect()->route('tenant.applications.show', $application);
            }
        }

        $property = Property::publiclyListed()->whereKey($property->id)->firstOrFail();

        return view('properties.apply', compact('property'));
    }

    /** @param array<string, mixed> $filters */
    private function filter(Builder $query, array $filters): void
    {
        foreach (PropertyMatchingService::FACILITY_PREFERENCES as $key => $label) {
            if (! isset($filters[$key])) {
                continue;
            }
            $category = substr($key, 4, -9);
            $query->whereNotNull('latitude')->whereNotNull('longitude')
                ->whereHas('liveabilityScoreRecord', fn (Builder $record): Builder => $record
                    ->where('calculation_version', LiveabilityScoreService::VERSION)->whereNotNull('calculated_at')
                    ->where('calculation_details->category_statuses->'.$category, 'available'))
                ->whereHas('officialNearbyFacilities', fn (Builder $facilities): Builder => $facilities
                    ->where('category', $category)->whereBetween('distance_meters', [0, $filters[$key]]))
                ->whereDoesntHave('officialNearbyFacilities', fn (Builder $facilities): Builder => $facilities
                    ->where('category', $category)->where(fn (Builder $invalid): Builder => $invalid->whereNull('distance_meters')->orWhere('distance_meters', '<', 0)));
        }
        foreach (['q' => ['title', 'city', 'state', 'address'], 'city' => ['city'], 'location' => ['city', 'state', 'address']] as $key => $columns) {
            if (isset($filters[$key])) {
                $term = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($filters[$key])).'%';
                $query->where(function (Builder $search) use ($columns, $term): void {
                    foreach ($columns as $column) {
                        $search->orWhereRaw('LOWER('.$column.") LIKE ? ESCAPE '!'", [$term]);
                    }
                });
            }
        }
        foreach (['min_rent' => '>=', 'max_rent' => '<='] as $key => $operator) {
            if (isset($filters[$key])) {
                $query->whereRaw('('.RentalPricingService::MONTHLY_SQL.') '.$operator.' CAST(? AS DECIMAL(14,2))', [(int) ($filters['occupants'] ?? 1), $filters[$key]]);
            }
        }
        if (isset($filters['property_type'])) {
            $query->where('property_type', $filters['property_type']);
        }
        if ($filters['available_only'] ?? false) {
            $query->whereRaw('total_slots > occupied_slots + reserved_slots');
        }
        if (isset($filters['preferred_gender']) || array_filter(array_intersect_key($filters, array_flip(['non_smoking', 'pet_friendly', 'student_friendly', 'working_adult_friendly', 'quiet_environment'])))) {
            $query->whereHas('rules', function (Builder $rules) use ($filters): void {
                if (isset($filters['preferred_gender'])) {
                    $rules->where('preferred_gender', $filters['preferred_gender']);
                }
                if ($filters['non_smoking'] ?? false) {
                    $rules->where('smoking_allowed', false);
                }
                if ($filters['pet_friendly'] ?? false) {
                    $rules->where('pets_allowed', true);
                }
                if ($filters['quiet_environment'] ?? false) {
                    $rules->where('quiet_environment', true);
                }
                if ($filters['student_friendly'] ?? false) {
                    $rules->whereRaw('LOWER(TRIM(preferred_occupation)) IN (?, ?, ?)', ['student', 'student_or_professional', 'any']);
                }
                if ($filters['working_adult_friendly'] ?? false) {
                    $rules->whereRaw('LOWER(TRIM(preferred_occupation)) IN (?, ?, ?, ?, ?)', ['professional', 'working adult', 'working_adult', 'student_or_professional', 'any']);
                }
            });
        }
    }
}
