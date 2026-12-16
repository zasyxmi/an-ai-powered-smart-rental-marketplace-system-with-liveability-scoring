<?php

namespace App\Http\Controllers;

use App\Models\Rental;
use App\Services\RentalBillSummaryService;
use App\Services\TenancyAgreementService;
use App\Services\TenantPortalService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class CustomerTenancyController extends Controller
{
    private function owned(Request $request): Builder
    {
        return Rental::where('customer_id', $request->user()->id)
            ->whereHas('rentalApplication.tenantProfile', fn (Builder $query) => $query->where('user_id', $request->user()->id));
    }

    public function index(Request $request, RentalBillSummaryService $bills): View
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(['active', 'awaiting_acceptance', 'declined', 'completed', 'terminated', 'cancelled', 'pending', 'pending_payment'])],
            'page' => ['nullable', 'integer', 'between:1,100000'],
        ]);
        $base = $this->owned($request);
        $counts = (clone $base)->selectRaw('status, COUNT(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status');
        $totals = ['monthly' => 0, 'future_monthly' => 0, 'confirmed' => 0, 'outstanding' => 0, 'upcoming' => 0];
        $next = null;
        $upcoming = null;
        $ignored = 0;
        $today = CarbonImmutable::now('Asia/Kuala_Lumpur')->toDateString();

        foreach ((clone $base)->with(['paymentSchedules', 'payments'])->lazyById(100) as $rental) {
            $rentalSummary = $bills->summarize($rental);
            foreach (['confirmed', 'outstanding', 'upcoming'] as $key) {
                $totals[$key] += $bills->cents($rentalSummary[$key]);
            }
            $ignored += $rentalSummary['ignored_payments'];
            if ($rental->status === 'active' && $rental->customer_accepted_at !== null && $rental->activated_at !== null) {
                $monthly = $bills->cents($rental->agreement_snapshot['terms']['monthly_rent'] ?? $rental->monthly_rent ?? '0.00');
                $totals['monthly'] += $monthly;
                if ($rental->start_date?->toDateString() > $today) {
                    $totals['future_monthly'] += $monthly;
                }
            }
            $candidate = $rentalSummary['next_due'];
            if ($candidate !== null && ($next === null || $candidate['bill']->due_date->lt($next['bill']->due_date))) {
                $next = $candidate;
            }
            $candidate = $rentalSummary['next_upcoming'];
            if ($candidate !== null && ($upcoming === null || $candidate['bill']->due_date->lt($upcoming['bill']->due_date))) {
                $upcoming = $candidate;
            }
        }

        $summary = array_map(fn (int $value): string => $bills->money($value), $totals);
        $query = (clone $base)->with([
            'property',
            'property.images' => fn ($query) => $query->orderBy('sort_order')->orderBy('id')->limit(1),
            'landlord:id,name',
        ]);
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        $tenancies = $query->orderByDesc('created_at')->orderByDesc('id')->paginate(12)->appends($filters);

        return view('customer.tenancies.index', compact('tenancies', 'counts', 'filters', 'summary', 'next', 'upcoming', 'ignored'));
    }

    private function tenancy(Request $request, int $id, TenancyAgreementService $agreements): Rental
    {
        $rental = $this->owned($request)->with(['property.images', 'property.landlordProfile', 'rentalApplication', 'landlord:id,name', 'paymentSchedules.paymentTransactions', 'payments.verifiedProviderPayment.paymentTransaction'])->findOrFail($id);
        if ($rental->agreement_snapshot !== null) {
            abort_unless(hash_equals($rental->agreement_hash ?? '', $agreements->hash($rental->agreement_snapshot)), 409, 'Agreement integrity check failed.');
        }

        return $rental;
    }

    public function show(Request $request, int $tenancy, RentalBillSummaryService $bills, TenancyAgreementService $agreements): View
    {
        $tenancy = $this->tenancy($request, $tenancy, $agreements);
        $summary = $bills->summarize($tenancy);
        $paymentRows = [];
        $portal = app(TenantPortalService::class);
        foreach ($summary['bills'] as $id => $row) {
            $paymentRows[$id] = $portal->payment($request->user(), $tenancy, $row);
        }
        $nextPayment = collect($paymentRows)->filter(fn ($payment) => $payment['row']['eligible'] && $bills->cents($payment['row']['remaining']) > 0)
            ->sortBy(fn ($payment) => $payment['row']['bill']->due_date->toDateString())->first();

        return view('customer.tenancies.show', compact('tenancy', 'summary', 'paymentRows', 'nextPayment'));
    }

    public function bill(Request $request, int $tenancy, int $bill, RentalBillSummaryService $bills, TenancyAgreementService $agreements): View
    {
        $tenancy = $this->tenancy($request, $tenancy, $agreements);
        $record = $tenancy->paymentSchedules->firstWhere('id', $bill);
        abort_unless($record, 404);
        $summary = $bills->summarize($tenancy);
        $row = $summary['bills'][$record->id];
        $paymentView = app(TenantPortalService::class)->payment($request->user(), $tenancy, $row);
        $attempt = $record->paymentTransactions()->unresolved()->latest('id')->first();
        $blockedExternal = $record->paymentTransactions()->whereIn('status', ['failed', 'cancelled'])->where(function ($query): void {
            $query->whereNotNull('provider_dispatched_at')->orWhereNotNull('provider_bill_code');
        })->exists();

        return view('customer.tenancies.bill', compact('tenancy', 'summary', 'row', 'attempt', 'blockedExternal', 'paymentView'));
    }
}
