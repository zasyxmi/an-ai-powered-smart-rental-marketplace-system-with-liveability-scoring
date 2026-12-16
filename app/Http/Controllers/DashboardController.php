<?php

namespace App\Http\Controllers;

use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\User;
use App\Services\RentalApplicationNotificationService;
use App\Services\RentalBillSummaryService;
use App\Services\TenantPortalService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(Request $request): RedirectResponse
    {
        $role = $request->user()->role;
        abort_unless(in_array($role, User::ROLES, true), 403);
        if ($role !== User::ROLE_ADMIN && ! $request->user()->hasVerifiedEmail()) {
            return redirect()->route('verification.notice');
        }

        return redirect()->route($role.'.dashboard');
    }

    public function tenant(Request $request, TenantPortalService $portal): View
    {
        return view('dashboards.tenant', ['portal' => $portal->dashboard($request->user())]);
    }

    public function landlord(Request $request, RentalApplicationNotificationService $notifications): View
    {
        $properties = Property::whereHas('landlordProfile', fn ($q) => $q->where('user_id', $request->user()->id));
        $applications = RentalApplication::whereIn('property_id', (clone $properties)->select('id'));
        $rentals = Rental::whereHas('rentalApplication.property.landlordProfile', fn ($q) => $q->where('user_id', $request->user()->id));
        $bills = app(RentalBillSummaryService::class);
        $collected = 0;
        $overdue = 0;
        $overdueCount = 0;
        foreach ((clone $rentals)->with(['paymentSchedules', 'payments.verifiedProviderPayment.paymentTransaction'])->lazyById(100) as $rental) {
            $summary = $bills->summarize($rental);
            $collected += $bills->cents($summary['confirmed']);
            foreach ($summary['bills'] as $row) {
                if ($row['payable'] && $row['bill']->due_date->toDateString() < now('Asia/Kuala_Lumpur')->toDateString()) {
                    $overdue += $bills->cents($row['remaining']);
                    $overdueCount++;
                }
            }
        }

        return view('dashboards.landlord', ['unseenApplications' => $notifications->unseenCount($request->user()),
            'verifiedCollected' => $bills->money($collected), 'overdueAmount' => $bills->money($overdue), 'overdueCount' => $overdueCount,
            'recentActivity' => $notifications->visible($request->user())->latest()->limit(4)->get(['id', 'data', 'created_at']),
            'propertyCount' => $properties->count(), 'pendingApplications' => $applications->where('status', 'pending')->count(),
            'activeTenancies' => (clone $rentals)->where('status', 'active')->count(),
            'expectedRent' => (clone $rentals)->where('status', 'active')->sum('monthly_rent')]);
    }
}
