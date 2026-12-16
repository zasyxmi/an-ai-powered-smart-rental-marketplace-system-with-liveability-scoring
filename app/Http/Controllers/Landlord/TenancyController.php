<?php

namespace App\Http\Controllers\Landlord;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\RentalPaymentSchedule;
use App\Services\MonthlyRentalScheduleService;
use App\Services\RentalApplicationNotificationService;
use App\Services\RentalPricingService;
use App\Services\SlotAvailabilityService;
use App\Services\TenancyAgreementService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class TenancyController extends Controller
{
    private function owned(Request $request, int $id): RentalApplication
    {
        return RentalApplication::whereHas('property.landlordProfile', fn (Builder $q): Builder => $q->where('user_id', $request->user()->id))->with(['property', 'tenantProfile.user', 'rental'])->findOrFail($id);
    }

    public function create(Request $request, int $application, MonthlyRentalScheduleService $schedules): View
    {
        $application = $this->owned($request, $application);
        $this->eligible($application);
        $proposal = $request->isMethod('post') ? $schedules->build($request->only(['start_date', 'duration_months', 'monthly_rent', 'payment_due_day', 'first_payment_due_date'])) : null;

        $applicationPricing = app(RentalPricingService::class)->application($application);

        return view('landlord.applications.tenancy', compact('application', 'proposal', 'applicationPricing'));
    }

    private function eligible(RentalApplication $application): void
    {
        abort_unless($application->status === 'approved', 409, 'Only approved applications can have a tenancy proposal.');
        $slots = app(SlotAvailabilityService::class);
        $capacity = $slots->calculate($application->property);
        abort_unless($slots->eligible($application->property) && $application->reservation_released_at === null && $application->requested_slots > 0 && $capacity['reserved'] >= $application->requested_slots, 409, 'Property or reservation is unavailable.');
        abort_if($application->rental !== null, 409, 'This application already has a tenancy.');
    }

    public function store(Request $request, int $application, MonthlyRentalScheduleService $schedules, TenancyAgreementService $agreements): RedirectResponse
    {
        $owned = $this->owned($request, $application);
        DB::transaction(function () use ($request, $owned, $schedules, $agreements): void {
            $property = Property::whereKey($owned->property_id)->lockForUpdate()->firstOrFail();
            $current = $this->owned($request, $owned->id);
            $current = RentalApplication::whereKey($current->id)->lockForUpdate()->firstOrFail();
            $current->load(['property', 'rental', 'tenantProfile']);
            app(SlotAvailabilityService::class)->sync($property);
            $current->setRelation('property', $property);
            $this->eligible($current);
            $terms = $schedules->build($request->only(['start_date', 'duration_months', 'monthly_rent', 'payment_due_day', 'first_payment_due_date']));
            abort_if($property->available_from && $terms['start_date'] < $property->available_from->format('Y-m-d'), 422, 'Tenancy cannot begin before property availability.');
            $applicationPricing = app(RentalPricingService::class)->application($current);
            $terms['pricing_snapshot'] = ['application_pricing' => $applicationPricing, 'final_monthly_rent' => $terms['monthly_rent'], 'negotiated' => $terms['monthly_rent'] !== $applicationPricing['monthly_rent']];
            $rows = $terms['schedule'];
            unset($terms['schedule']);
            $rental = new Rental;
            $rental->forceFill($terms + ['rental_application_id' => $current->id, 'property_id' => $property->id, 'landlord_id' => $request->user()->id, 'customer_id' => $current->tenantProfile->user_id, 'occupied_slots' => $current->requested_slots, 'status' => 'awaiting_acceptance', 'customer_accepted_at' => null, 'activated_at' => null])->save();
            foreach ($rows as $row) {
                $invoice = new RentalPaymentSchedule;
                $invoice->forceFill($row + ['rental_id' => $rental->id])->save();
            }
            $agreements->snapshot($rental);
            app(RentalApplicationNotificationService::class)->afterCommit($current->id, 'agreement_ready');
        }, 3);

        return redirect()->route('landlord.applications.show', $application)->with('success', 'Monthly tenancy proposal saved awaiting customer acceptance. No payment is payable or collected at this stage.');
    }
}
