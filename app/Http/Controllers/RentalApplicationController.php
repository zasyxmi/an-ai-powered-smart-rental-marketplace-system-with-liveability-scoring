<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreRentalApplicationRequest;
use App\Models\Property;
use App\Models\RentalApplication;
use App\Models\User;
use App\Services\ApplicationConversationService;
use App\Services\RentalApplicationNotificationService;
use App\Services\RentalPricingService;
use App\Services\SlotAvailabilityService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RentalApplicationController extends Controller
{
    public function store(StoreRentalApplicationRequest $request, Property $property): RedirectResponse
    {
        $application = DB::transaction(function () use ($request, $property): RentalApplication {
            $customer = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            abort_unless($customer->role === 'tenant' && $customer->account_status === 'active' && $customer->hasVerifiedEmail(), 403);
            $listing = Property::whereKey($property->id)->lockForUpdate()->firstOrFail();
            app(SlotAvailabilityService::class)->sync($listing);
            $profile = $customer->tenantProfile;
            if ($profile !== null) {
                if ($profile->rentalApplications()->where('property_id', $listing->id)->whereNull('reservation_released_at')->whereNotIn('status', ['rejected', 'cancelled', 'expired', 'withdrawn'])->exists()) {
                    throw ValidationException::withMessages(['application' => 'You already have an active application for this property.']);
                }
            }
            abort_unless(Property::publiclyListed()->whereKey($listing->id)->exists(), 404);
            abort_if($listing->landlordProfile->user_id === $customer->id, 403);
            $data = $request->safe()->only(['move_in_date', 'duration_months', 'requested_slots', 'message']);
            if ($data['requested_slots'] > $listing->total_slots - $listing->occupied_slots - $listing->reserved_slots) {
                throw ValidationException::withMessages(['requested_slots' => 'The requested number of occupants exceeds available slots.']);
            }
            if ($listing->available_from && $data['move_in_date'] < $listing->available_from->format('Y-m-d')) {
                throw ValidationException::withMessages(['move_in_date' => 'Choose a date on or after the property availability date.']);
            }
            $minimum = $listing->rules?->minimum_stay_months ?? $listing->rules?->minimum_rental_months ?? 1;
            if ($data['duration_months'] < $minimum) {
                throw ValidationException::withMessages(['duration_months' => 'The rental duration is shorter than the property minimum stay.']);
            }
            $profile = $customer->tenantProfile()->firstOrCreate();
            $application = new RentalApplication($data);
            $application->property()->associate($listing);
            $application->tenantProfile()->associate($profile);
            $application->pricing_snapshot = app(RentalPricingService::class)->calculate($listing->pricing_type ?? 'fixed', $listing->monthly_rent, $data['requested_slots'], $data['duration_months']);
            $application->status = 'pending';
            $application->submitted_at = now();
            $application->save();
            app(ApplicationConversationService::class)->openForSubmission($application, $listing);
            app(RentalApplicationNotificationService::class)->afterCommit($application->id, 'submitted');

            return $application;
        }, 3);

        return redirect()->route('tenant.applications.show', $application)->with('status', 'Your rental application was submitted successfully.');
    }
}
