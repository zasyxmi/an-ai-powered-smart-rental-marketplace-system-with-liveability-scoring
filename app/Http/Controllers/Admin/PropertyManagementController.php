<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminActionAudit;
use App\Models\Property;
use App\Models\User;
use App\Notifications\PropertyModerated;
use App\Services\AdminAuditService;
use App\Services\GmailApiService;
use App\Services\LiveabilityScoreService;
use App\Services\ProfilePhotoService;
use App\Services\SlotAvailabilityService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PropertyManagementController extends Controller
{
    public const SORTS = ['newest' => 'Newest', 'oldest' => 'Oldest', 'rent_low' => 'Rent low to high', 'rent_high' => 'Rent high to low', 'score_high' => 'Score high to low', 'score_low' => 'Score low to high', 'name' => 'Name A–Z'];

    public const FILTERS = [
        'property_type' => Property::TYPES,
        'furnishing' => ['unfurnished', 'partially_furnished', 'fully_furnished'],
        'pricing_type' => ['fixed', 'per_pax'],
        'status' => ['active', 'inactive', 'archived', 'full', 'rented'],
        'moderation' => ['clear', 'hidden'],
        'availability' => ['discoverable', 'unavailable'],
    ];

    public function index(Request $request, SlotAvailabilityService $slots): View
    {
        Gate::authorize('adminViewAny', Property::class);
        $rules = ['q' => ['nullable', 'string', 'max:100'], 'sort' => ['nullable', Rule::in(array_keys(self::SORTS))],
            'per_page' => ['nullable', 'integer', Rule::in([10, 25, 50])], 'page' => ['nullable', 'integer', 'min:1', 'max:2147483647']];
        foreach (self::FILTERS as $key => $options) {
            $rules[$key] = ['nullable', Rule::in($options)];
        }
        $rules += ['min_rent' => ['nullable', 'numeric', 'min:0', 'max:999999999'], 'max_rent' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'min_score' => ['nullable', 'numeric', 'min:0', 'max:100'], 'max_score' => ['nullable', 'numeric', 'min:0', 'max:100']];
        $filters = $request->validate($rules);
        foreach (['rent', 'score'] as $range) {
            if (isset($filters['min_'.$range], $filters['max_'.$range]) && $filters['min_'.$range] > $filters['max_'.$range]) {
                throw ValidationException::withMessages(['max_'.$range => 'The maximum must be at least the minimum.']);
            }
        }
        $visible = Property::publiclyListed()->select('properties.id');
        $reliableScore = fn ($score) => $score->where('calculation_version', LiveabilityScoreService::VERSION)
            ->whereNotNull('calculated_at')->whereColumn('overall_score', 'properties.liveability_score');
        $query = $slots->withOccupancyDiagnostics(Property::query())
            ->with(['landlordProfile.user:id,name', 'images' => fn ($images) => $images->orderByDesc('is_cover')->orderBy('sort_order')->orderBy('id')->limit(1)])
            ->withExists(['liveabilityScoreRecord as score_current' => $reliableScore]);
        if (! empty($filters['q']) || ($filters['q'] ?? '') === '0') {
            $pattern = '%'.strtr($filters['q'], ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($q) => $q->whereRaw("title LIKE ? ESCAPE '!'", [$pattern])->orWhereRaw("city LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("state LIKE ? ESCAPE '!'", [$pattern])->orWhereRaw("address LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereHas('landlordProfile.user', fn ($owner) => $owner->whereRaw("name LIKE ? ESCAPE '!'", [$pattern])->orWhereRaw("email LIKE ? ESCAPE '!'", [$pattern])));
        }
        foreach (['property_type', 'furnishing', 'pricing_type', 'status'] as $column) {
            if (isset($filters[$column])) {
                $query->where($column, $filters[$column]);
            }
        }
        match ($filters['moderation'] ?? '') {
            'hidden' => $query->whereNotNull('moderation_hidden_at'), 'clear' => $query->whereNull('moderation_hidden_at'), default => null,
        };
        match ($filters['availability'] ?? '') {
            'discoverable' => $query->whereIn('properties.id', clone $visible), 'unavailable' => $query->whereNotIn('properties.id', clone $visible), default => null,
        };
        foreach (['min_rent' => ['monthly_rent', '>='], 'max_rent' => ['monthly_rent', '<='], 'min_score' => ['liveability_score', '>='], 'max_score' => ['liveability_score', '<=']] as $key => [$column,$operator]) {
            if (isset($filters[$key])) {
                $query->where($column, $operator, $filters[$key]);
            }
        }
        if (isset($filters['min_score']) || isset($filters['max_score'])) {
            $query->whereHas('liveabilityScoreRecord', $reliableScore);
        }
        match ($filters['sort'] ?? 'newest') {
            'oldest' => $query->orderBy('created_at'), 'rent_low' => $query->orderBy('monthly_rent'),
            'rent_high' => $query->orderByDesc('monthly_rent'), 'name' => $query->orderBy('title'),
            'score_high' => $query->orderByDesc('score_current')->orderByRaw('liveability_score IS NULL')->orderByDesc('liveability_score'),
            'score_low' => $query->orderByDesc('score_current')->orderByRaw('liveability_score IS NULL')->orderBy('liveability_score'),
            default => $query->orderByDesc('created_at'),
        };
        $properties = $query->orderByDesc('properties.id')->paginate((int) ($filters['per_page'] ?? 10))->appends($filters);
        $capacity = DB::query()->fromSub($slots->withOccupancyDiagnostics(Property::query())->toBase(), 'capacity')
            ->selectRaw('SUM(total_slots) as total, SUM(COALESCE(actual_occupied,0)) as occupied')
            ->selectRaw('SUM(CASE WHEN total_slots < 1 OR invalid_occupied = 1 OR invalid_reservations = 1 OR total_slots < COALESCE(actual_occupied,0) + COALESCE(actual_reserved,0) THEN 1 ELSE 0 END) as invalid')->first();
        $summary = ['Total properties' => Property::count(), 'Discoverable listings' => DB::query()->fromSub($visible, 'visible')->count(),
            'Hidden by admin' => Property::whereNotNull('moderation_hidden_at')->count(),
            'Occupied / total slots' => $capacity->invalid ? 'Unavailable' : (int) $capacity->occupied.' / '.(int) $capacity->total];

        return view('admin.properties.index', compact('properties', 'summary', 'filters', 'slots'));
    }

    public function show(int $property, SlotAvailabilityService $slots, ProfilePhotoService $photos): View
    {
        Gate::authorize('adminViewAny', Property::class);
        $listing = $slots->withOccupancyDiagnostics(Property::query())->with(['landlordProfile.user:id,name,email,phone,role,account_status,email_verified_at,profile_photo_path', 'rules', 'liveabilityScoreRecord',
            'images' => fn ($q) => $q->orderByDesc('is_cover')->orderBy('sort_order')->limit(12),
            'officialNearbyFacilities' => fn ($q) => $q->orderBy('distance_meters')->limit(15)])->findOrFail($property);
        $owner = $listing->landlordProfile?->user;
        $ownerUrl = $owner && Gate::allows('view', $owner) ? route('admin.users.show', $owner) : null;
        $avatar = $ownerUrl && $photos->ownedPath($owner->id, $owner->profile_photo_path) ? route('admin.users.avatar', $owner) : null;
        $applications = $listing->rentalApplications()->with('tenantProfile.user:id,name')->latest('id')->limit(10)->get();
        $rentals = $listing->rentals()->with('customer:id,name')->latest('rentals.id')->limit(10)->get();
        $history = app(AdminAuditService::class)->available() ? AdminActionAudit::query()->where('target_type', 'property')->where('target_id', $listing->id)
            ->whereIn('action', ['property.listing.hidden', 'property.listing.restored'])->latest('id')->limit(10)->get() : collect();
        $capacity = $slots->overview($listing);

        return view('admin.properties.show', compact('listing', 'owner', 'ownerUrl', 'avatar', 'applications', 'rentals', 'history', 'capacity') + [
            'discoverable' => Property::publiclyListed()->whereKey($listing->id)->exists(),
        ]);
    }

    public function moderate(Request $request, int $property, string $action, AdminAuditService $audit): RedirectResponse
    {
        Gate::authorize('adminViewAny', Property::class);
        $data = Validator::make($request->request->all(), [
            'reason' => ['required', 'string', 'min:10', 'max:500'], 'current_password' => ['required', 'string', 'max:72'],
            'revision' => ['required', 'string', 'size:64'],
        ])->validate();
        $hide = $action === 'hide';
        DB::transaction(function () use ($request, $property, $hide, $audit, $data): void {
            $admin = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            $listing = Property::query()->lockForUpdate()->findOrFail($property);
            Gate::forUser($admin)->authorize('adminModerate', $listing);
            if (strlen($data['current_password']) > 72 || str_contains($data['current_password'], "\0") || ! Hash::check($data['current_password'], $admin->password)) {
                throw ValidationException::withMessages(['current_password' => 'Your administrator password is incorrect.']);
            }
            abort_unless($audit->available(), 503);
            abort_unless($listing->isModerationHidden() !== $hide && hash_equals($listing->moderationVersion(), $data['revision']), 409);
            $owner = $listing->landlordProfile?->user;
            if (! $listing->forceFill(['moderation_hidden_at' => $hide ? now() : null, 'moderation_revision' => (string) Str::uuid()])->save()) {
                throw new \RuntimeException('The moderation change could not be saved.');
            }
            $audit->propertyModerated($admin, $listing, $owner?->id, $hide, $data['reason']);
            if ($owner?->role === User::ROLE_LANDLORD) {
                DB::afterCommit(fn () => $this->notifyOwner($owner, $listing, $hide));
            }
        }, 3);

        return redirect()->route('admin.properties.show', $property)->with('status', $hide ? 'Listing hidden.' : 'Moderation restriction removed.');
    }

    private function notifyOwner(User $owner, Property $listing, bool $hide): void
    {
        $notice = new PropertyModerated($listing->id, $listing->title, $hide);
        try {
            $owner->notifyNow($notice);
        } catch (\Throwable) {
            Log::warning('property.moderation_notice_failed', ['property_id' => $listing->id]);
        }
        $gmail = app(GmailApiService::class);
        if ($owner->hasVerifiedEmail() && $gmail->readiness()['ready']) {
            try {
                $gmail->sendPropertyModeration($owner->email, $notice->message());
                Log::info('property.moderation_email_provider_accepted', ['property_id' => $listing->id]);
            } catch (\Throwable) {
                Log::warning('property.moderation_email_unconfirmed', ['property_id' => $listing->id]);
            }
        }
    }
}
