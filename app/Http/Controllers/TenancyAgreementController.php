<?php

namespace App\Http\Controllers;

use App\Models\Rental;
use App\Services\RentalApplicationNotificationService;
use App\Services\TenancyAgreementService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class TenancyAgreementController extends Controller
{
    private function owned(Request $request): Builder
    {
        return Rental::where(function (Builder $q) use ($request): void {
            if ($request->user()->role === 'tenant') {
                $q->where('customer_id', $request->user()->id)->whereHas('rentalApplication.tenantProfile', fn ($p) => $p->where('user_id', $request->user()->id));
            } elseif ($request->user()->role === 'landlord') {
                $q->where('landlord_id', $request->user()->id)->whereHas('rentalApplication.property.landlordProfile', fn ($p) => $p->where('user_id', $request->user()->id));
            } else {
                $q->whereRaw('1=0');
            }
        });
    }

    public function index(Request $request): View
    {
        abort_unless($request->user()->role === 'tenant', 403);
        $agreements = $this->owned($request)->orderByDesc('id')->paginate(15);

        return view('agreements.index', compact('agreements'));
    }

    public function show(Request $request, int $agreement, TenancyAgreementService $service): View
    {
        $rental = $this->owned($request)->findOrFail($agreement);
        if (! $rental->agreement_snapshot) {
            DB::transaction(function () use ($rental, $service): void {
                $fresh = Rental::whereKey($rental->id)->lockForUpdate()->firstOrFail();
                $service->snapshot($fresh);
            });
            $rental->refresh();
        }
        abort_unless(hash_equals($rental->agreement_hash, $service->hash($rental->agreement_snapshot)), 409, 'Agreement integrity check failed.');
        app(RentalApplicationNotificationService::class)->markAgreementSeen($request->user(), $rental->id);

        return view('agreements.show', compact('rental'));
    }

    public function update(Request $request, int $agreement, TenancyAgreementService $service): RedirectResponse
    {
        abort_unless($request->user()->role === 'tenant', 403);
        $rental = $this->owned($request)->findOrFail($agreement);
        $data = $request->validate(['decision' => ['required', Rule::in(['accept', 'decline'])], 'agreement_hash' => ['required', 'string', 'size:64'], 'agreement_version' => ['required', 'string', 'max:40'], 'acknowledged' => ['exclude_unless:decision,accept', 'required', 'accepted'], 'reason' => ['nullable', 'string', 'max:2000']]);
        $service->decide($request->user(), $rental, $data);

        return redirect()->route('agreements.show', $rental)->with('success', $data['decision'] === 'accept' ? 'Agreement acknowledged and tenancy activated. No payment was collected or recurring payment authorized.' : 'Agreement declined. Its schedules are cancelled and cannot become payable.');
    }
}
