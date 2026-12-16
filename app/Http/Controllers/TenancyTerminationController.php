<?php

namespace App\Http\Controllers;

use App\Models\Rental;
use App\Models\TenancyTermination;
use App\Notifications\TenancyTerminationAlert;
use App\Policies\TenancyTerminationPolicy;
use App\Services\Payments\RentalReceiptService;
use App\Services\RentalBillSummaryService;
use App\Services\TenancyTerminationService;
use App\Services\TenancyTerminationSettlement;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class TenancyTerminationController extends Controller
{
    public function __construct(private TenancyTerminationPolicy $policy) {}

    public function index(Request $request, int $tenancy, TenancyTerminationService $workflow, RentalBillSummaryService $bills, TenancyTerminationSettlement $settlements): View
    {
        $rental = $this->owned($request, $tenancy);
        $available = Schema::hasTable('tenancy_terminations');

        return view('terminations.index', [
            'rental' => $rental, 'available' => $available, 'eligible' => $workflow->eligible($rental),
            'records' => $available ? TenancyTermination::where('rental_id', $tenancy)->latest('id')->paginate(15) : null,
            'open' => $available && TenancyTermination::where('active_rental_id', $tenancy)->exists(),
            'balance' => $bills->summarize($rental)['outstanding'],
            'cap' => $settlements->maximum($rental, 'tenant_early'),
        ]);
    }

    public function store(Request $request, int $tenancy, TenancyTerminationService $workflow): RedirectResponse
    {
        $rental = $this->owned($request, $tenancy);
        abort_unless(Schema::hasTable('tenancy_terminations'), 503);
        $data = $request->validate([
            'type' => ['required', 'string', Rule::in(array_keys(TenancyTermination::TYPES))],
            'date' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
            'notice' => ['required_if:type,abandonment', 'nullable', 'string', 'max:500'],
            'agree' => ['accepted'],
        ]);
        $termination = $workflow->propose($request->user(), $rental, $data);

        return redirect()->route($request->user()->role.'.terminations.show', [$rental, $termination])->with('status', 'Termination proposal recorded.');
    }

    public function show(Request $request, int $tenancy, int $termination, TenancyTerminationService $workflow, TenancyTerminationSettlement $settlements): View
    {
        $rental = $this->owned($request, $tenancy);
        abort_unless(Schema::hasTable('tenancy_terminations'), 503);
        $record = TenancyTermination::where('rental_id', $tenancy)->findOrFail($termination);

        return view('terminations.show', [
            'rental' => $rental, 'record' => $record, 'admin' => false, 'ready' => $workflow->ready($record), 'today' => $workflow->today(),
            'events' => DB::table('tenancy_termination_events')->where('termination_id', $record->id)->orderByDesc('id')->paginate(20),
            'current' => $settlements->calculate($rental, $record), 'refundState' => $record->finalized_at ? $record->refundState() : null,
        ]);
    }

    public function update(Request $request, int $tenancy, int $termination, TenancyTerminationService $workflow): RedirectResponse
    {
        $rental = $this->owned($request, $tenancy);
        abort_unless(Schema::hasTable('tenancy_terminations'), 503);
        $data = $request->validate([
            'action' => ['required', Rule::in(['accept', 'reject', 'cancel', 'hold', 'revise', 'handover', 'finalize', 'refund_report', 'refund_acknowledge'])],
            'revision' => ['required', 'integer', 'min:1'],
            'date' => ['required_if:action,revise,handover', 'nullable', 'date_format:Y-m-d'],
            'reason' => ['required_if:action,revise,reject,cancel,hold', 'nullable', 'string', 'min:10', 'max:1000'],
            'agree' => Rule::when(in_array($request->input('action'), ['revise', 'accept', 'handover', 'refund_report', 'refund_acknowledge'], true), ['required', 'accepted']),
            'fee' => ['nullable', 'regex:/\A[0-9]{1,10}(?:\.[0-9]{1,2})?\z/'],
            'held' => ['nullable', 'regex:/\A[0-9]{1,10}(?:\.[0-9]{1,2})?\z/'],
            'deduction' => ['nullable', 'regex:/\A[0-9]{1,10}(?:\.[0-9]{1,2})?\z/'],
            'deposit_evidence' => ['nullable', 'string', 'max:350'],
        ]);
        $workflow->transition($request->user(), $rental, $termination, $data['action'], $data);

        return redirect()->route($request->user()->role.'.terminations.show', [$rental, $termination])->with('status', 'Termination record updated.');
    }

    public function download(Request $request, int $tenancy, int $termination, RentalReceiptService $receipts, TenancyTerminationSettlement $settlements): Response
    {
        $rental = $this->owned($request, $tenancy);
        abort_unless(Schema::hasTable('tenancy_terminations'), 503);
        $record = TenancyTermination::where('rental_id', $tenancy)->whereNotNull('finalized_at')->findOrFail($termination);
        $current = $settlements->calculate($rental, $record);
        $refundState = $record->refundState();
        $pdf = app('dompdf.wrapper')->setOptions($receipts->renderingOptions())->setPaper('a4')
            ->loadView('terminations.statement', compact('rental', 'record', 'current', 'refundState'));

        return $pdf->download('SmartRental-settlement-'.$record->id.'.pdf')->header('Cache-Control', 'private, no-store');
    }

    public function notification(Request $request, string $notification): RedirectResponse
    {
        $alert = $request->user()->notifications()->where('type', TenancyTerminationAlert::class)->findOrFail($notification);
        $rental = $this->owned($request, (int) ($alert->data['tenancy_id'] ?? 0));
        $alert->markAsRead();

        return redirect()->route($request->user()->role.'.terminations.index', $rental);
    }

    private function owned(Request $request, int $id): Rental
    {
        $actor = $request->user();
        $column = $actor->role === 'landlord' ? 'landlord_id' : 'customer_id';
        $rental = Rental::where($column, $actor->id)->with(['property', 'customer:id,name', 'landlord:id,name', 'rentalApplication.tenantProfile'])->findOrFail($id);
        abort_unless($this->policy->participate($actor, $rental), 404);

        return $rental;
    }
}
