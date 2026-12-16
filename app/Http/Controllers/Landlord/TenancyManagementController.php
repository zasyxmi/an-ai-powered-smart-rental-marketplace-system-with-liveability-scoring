<?php

namespace App\Http\Controllers\Landlord;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Models\Rental;
use App\Services\Payments\MoneyConverter;
use App\Services\Payments\PaymentAllocationService;
use App\Services\RentalBillSummaryService;
use App\Services\SlotAvailabilityService;
use App\Services\TenancyAgreementService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class TenancyManagementController extends Controller
{
    public const STATUSES = ['active', 'awaiting_acceptance', 'declined', 'completed', 'terminated', 'cancelled', 'pending', 'pending_payment'];

    private function owned(Request $request): Builder
    {
        return Rental::whereHas('rentalApplication.property.landlordProfile', fn (Builder $q): Builder => $q->where('user_id', $request->user()->id));
    }

    public function index(Request $request, SlotAvailabilityService $slots): View
    {
        $filters = $request->validate(['property_id' => ['nullable', 'integer', 'min:1'], 'status' => ['nullable', Rule::in(self::STATUSES)], 'q' => ['nullable', 'string', 'max:120'], 'page' => ['nullable', 'integer', 'between:1,100000'], 'occupancy_page' => ['nullable', 'integer', 'between:1,100000']]);
        $base = $this->owned($request);
        $counts = (clone $base)->selectRaw('status, COUNT(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status');
        $expected = (clone $base)->where('status', 'active')->sum('monthly_rent');
        $current = (clone $base)->where('status', 'active')->whereDate('start_date', '<=', today())->where(fn ($q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', today()))->sum('monthly_rent');
        $future = (clone $base)->where('status', 'active')->whereDate('start_date', '>', today())->sum('monthly_rent');
        $query = (clone $base)->with(['property:id,title,address,city,state,postcode', 'property.images' => fn ($images) => $images->orderBy('sort_order')->orderBy('id')->limit(1), 'tenantProfile:id,user_id', 'tenantProfile.user:id,name'])->withCount('paymentSchedules');
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['property_id'])) {
            $query->whereHas('rentalApplication', fn ($q) => $q->where('property_id', $filters['property_id']));
        }
        if (isset($filters['q']) && trim($filters['q']) !== '') {
            $term = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($filters['q'])).'%';
            $query->where(function (Builder $search) use ($term, $filters): void {
                $search->whereRaw("LOWER(agreement_reference) LIKE ? ESCAPE '!'", [$term])->orWhereHas('property', fn ($q) => $q->whereRaw("LOWER(title) LIKE ? ESCAPE '!'", [$term]))->orWhereHas('tenantProfile.user', fn ($q) => $q->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$term]));
                if (preg_match('/\A#?([0-9]+)\z/', trim($filters['q']), $reference)) {
                    $search->orWhere('rentals.id', (int) $reference[1]);
                }
            });
        }
        $tenancies = $query->orderByDesc('created_at')->orderByDesc('id')->paginate(15)->appends($filters);
        $propertiesQuery = Property::whereHas('landlordProfile', fn ($q) => $q->where('user_id', $request->user()->id));
        $propertyOptions = (clone $propertiesQuery)->orderBy('title')->get(['id', 'title']);
        $properties = $slots->withOccupancy($propertiesQuery)->with(['images' => fn ($q) => $q->orderBy('sort_order')->orderBy('id')->limit(1)])->orderByDesc('id')->paginate(8, ['*'], 'occupancy_page')->appends($filters);
        $occupancies = $properties->getCollection()->mapWithKeys(fn (Property $p): array => [$p->id => $slots->overview($p)])->all();

        return view('landlord.tenancies.index', ['tenancies' => $tenancies, 'counts' => $counts, 'total' => $counts->sum(), 'expected' => $expected, 'current' => $current, 'future' => $future, 'filters' => $filters, 'properties' => $properties, 'propertyOptions' => $propertyOptions, 'occupancies' => $occupancies, 'statuses' => self::STATUSES]);
    }

    public function show(Request $request, int $tenancy, TenancyAgreementService $agreements, PaymentAllocationService $allocations, RentalBillSummaryService $bills, MoneyConverter $money): View
    {
        $tenancy = $this->owned($request)->with(['property', 'tenantProfile:id,user_id', 'tenantProfile.user:id,name', 'rentalApplication', 'paymentSchedules'])->findOrFail($tenancy);
        if ($tenancy->agreement_snapshot !== null) {
            abort_unless(hash_equals($tenancy->agreement_hash ?? '', $agreements->hash($tenancy->agreement_snapshot)), 409, 'Agreement snapshot integrity check failed.');
        }

        $allocationRows = $allocations->landlordSummary($tenancy, $bills, $money);
        $billSummary = $bills->summarize($tenancy);

        return view('landlord.tenancies.show', compact('tenancy', 'allocationRows', 'billSummary'));
    }
}
