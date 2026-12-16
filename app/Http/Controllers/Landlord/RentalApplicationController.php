<?php

namespace App\Http\Controllers\Landlord;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Models\RentalApplication;
use App\Services\ApplicationConversationService;
use App\Services\RentalApplicationNotificationService;
use App\Services\SlotAvailabilityService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class RentalApplicationController extends Controller
{
    private function owned(Request $request): Builder
    {
        return RentalApplication::whereHas('property.landlordProfile', fn (Builder $query): Builder => $query->where('user_id', $request->user()->id));
    }

    public function index(Request $request): View
    {
        $filters = $request->validate(['status' => ['nullable', Rule::in(['pending', 'approved', 'rejected'])], 'property_id' => ['nullable', 'integer', 'min:1']]);
        $base = $this->owned($request);
        $counts = (clone $base)->selectRaw('status, COUNT(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status');
        $total = $counts->sum();
        $query = (clone $base)->with(['property:id,title,monthly_rent', 'property.images' => fn ($images) => $images->orderBy('sort_order')->orderBy('id')->limit(1), 'tenantProfile:id,user_id', 'tenantProfile.user']);
        foreach (['status', 'property_id'] as $key) {
            if (! empty($filters[$key])) {
                $query->where($key, $filters[$key]);
            }
        }
        $applications = $query->orderByDesc('id')->paginate(15)->appends($filters);
        app(RentalApplicationNotificationService::class)->markSeen($request->user(), $applications->modelKeys());
        $properties = Property::whereHas('landlordProfile', fn (Builder $query): Builder => $query->where('user_id', $request->user()->id))->orderBy('title')->get(['id', 'title']);

        return view('landlord.applications.index', compact('applications', 'counts', 'total', 'filters', 'properties'));
    }

    public function show(Request $request, int $application): View
    {
        $application = $this->owned($request)->with(['property', 'tenantProfile:id,user_id', 'tenantProfile.user'])->findOrFail($application);
        app(RentalApplicationNotificationService::class)->markSeen($request->user(), [$application->id]);
        $chatEntry = app(ApplicationConversationService::class)->entry($request->user(), $application);

        return view('landlord.applications.show', compact('application', 'chatEntry'));
    }

    public function update(Request $request, int $application): RedirectResponse
    {
        $owned = $this->owned($request)->findOrFail($application);
        $data = $request->validate(['decision' => ['required', Rule::in(['approve', 'reject'])], 'rejection_reason' => ['nullable', 'string', 'max:2000']]);
        DB::transaction(function () use ($request, $owned, $data): void {
            $property = Property::whereKey($owned->property_id)->lockForUpdate()->firstOrFail();
            abort_unless($property->landlordProfile->user_id === $request->user()->id, 404);
            $current = RentalApplication::whereKey($owned->id)->where('property_id', $property->id)->lockForUpdate()->firstOrFail();
            abort_unless($current->status === 'pending', 409, 'This application has already been reviewed.');
            $slots = app(SlotAvailabilityService::class);
            $slots->sync($property);
            if ($data['decision'] === 'approve') {
                abort_unless(Property::publiclyListed()->whereKey($property->id)->exists() && $current->requested_slots > 0 && $current->requested_slots <= $property->total_slots - $property->occupied_slots - $property->reserved_slots, 409, 'This property is unavailable for approval.');
                abort_if($property->available_from && $current->move_in_date->lt($property->available_from), 409, 'The requested move-in date is no longer available.');

            }
            $current->status = $data['decision'] === 'approve' ? 'approved' : 'rejected';
            $current->reviewed_at = now();
            $current->reviewed_by = $request->user()->id;
            $current->rejection_reason = $data['decision'] === 'reject' ? ($data['rejection_reason'] ?? null) : null;
            $current->save();
            $slots->sync($property);
            app(RentalApplicationNotificationService::class)->afterCommit($current->id, $current->status);
        }, 3);

        return redirect()->route('landlord.applications.show', $application)->with('success', $data['decision'] === 'approve' ? 'Application approved. Requested slots are reserved; no tenancy has been activated.' : 'Application rejected. No slots were reserved by this pending application.');
    }
}
