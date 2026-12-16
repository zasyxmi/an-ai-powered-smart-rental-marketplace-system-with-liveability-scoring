<?php

namespace App\Http\Controllers\Landlord;

use App\Http\Controllers\Controller;
use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\RentalPaymentSchedule;
use App\Models\User;
use App\Services\Payments\LandlordPaymentHistoryService;
use App\Services\Payments\MoneyConverter;
use App\Services\Payments\PaymentAllocationService;
use App\Services\Payments\ReceiptAccessService;
use App\Services\RentalBillSummaryService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class RentCollectionController extends Controller
{
    public function index(Request $request, LandlordPaymentHistoryService $history, RentalBillSummaryService $bills, ReceiptAccessService $receipts): View
    {
        $filters = $request->validate(['tab' => ['nullable', Rule::in(['history', 'bills'])],
            'property' => ['nullable', 'integer', 'min:1'], 'tenant' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', Rule::in(PaymentTransaction::STATUSES)],
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', Rule::when($request->filled('from'), 'after_or_equal:from')],
            'reference' => ['nullable', 'string', 'max:26', 'regex:/\A[a-zA-Z0-9]*\z/'], 'page' => ['nullable', 'integer', 'between:1,100000']]);
        $tab = $filters['tab'] ?? 'history';
        $transactions = null;
        $schedules = null;
        $rows = collect();
        if ($tab === 'history') {
            $query = $history->filtered($request->user(), $filters)->with('payer:id,name');
            if (! empty($filters['tenant'])) {
                $query->where('payer_id', $filters['tenant']);
            }
            $transactions = $query->orderByRaw('COALESCE(paid_at, initiated_at) DESC')->orderByDesc('id')->paginate(15)->appends($filters);
            $rows = $transactions->getCollection()->mapWithKeys(fn (PaymentTransaction $transaction) => [$transaction->id => $history->present($transaction)]);
        } else {
            $query = RentalPaymentSchedule::whereIn('rental_id', $history->rentals($request->user())->select('rentals.id'))
                ->with(['rental.property', 'rental.customer:id,name', 'rental.paymentSchedules', 'rental.payments.verifiedProviderPayment.paymentTransaction'])
                ->withExists(['paymentTransactions as processing' => fn (Builder $query) => $query->whereIn('status', PaymentTransaction::UNRESOLVED)]);
            if (! empty($filters['property'])) {
                $query->whereHas('rental.rentalApplication', fn (Builder $query) => $query->where('property_id', $filters['property']));
            }
            if (! empty($filters['tenant'])) {
                $query->whereHas('rental', fn (Builder $query) => $query->where('customer_id', $filters['tenant']));
            }
            $schedules = $query->orderByDesc('due_date')->orderByDesc('id')->paginate(15)->appends($filters);
            $summaries = [];
            foreach ($schedules as $schedule) {
                $summaries[$schedule->rental_id] ??= $bills->summarize($schedule->rental);
                $rows->put($schedule->id, $summaries[$schedule->rental_id]['bills'][$schedule->id]);
            }
        }
        $properties = Property::whereHas('landlordProfile', fn (Builder $query) => $query->where('user_id', $request->user()->id))->orderBy('title')->get(['id', 'title']);
        $tenants = User::whereIn('id', $history->rentals($request->user())->select('customer_id'))->orderBy('name')->get(['id', 'name']);

        return view('landlord.payments.index', ['tab' => $tab, 'filters' => $filters, 'transactions' => $transactions, 'schedules' => $schedules,
            'rows' => $rows, 'properties' => $properties, 'tenants' => $tenants, 'statuses' => LandlordPaymentHistoryService::LABELS,
            'summary' => $history->summary($request->user()) + $history->obligations($request->user(), $bills),
            'receiptReferences' => $transactions ? $receipts->availableReferences($request->user(), $transactions->getCollection()->modelKeys()) : []]);
    }

    public function show(Request $request, int $transaction, LandlordPaymentHistoryService $history, RentalBillSummaryService $bills, PaymentAllocationService $allocations, MoneyConverter $money, ReceiptAccessService $receipts): View
    {
        $transaction = $history->records($request->user())->with('payer:id,name')->whereKey($transaction)->firstOrFail();
        $bill = $transaction->rentalBill;
        $row = $history->present($transaction);
        $summary = $bills->summarize($bill->rental);
        $allocation = null;
        if ($row['verified']) {
            $allocation = collect($allocations->landlordSummary($bill->rental, $bills, $money))->firstWhere('sequence', $bill->billing_sequence);
        }

        return view('landlord.payments.show', ['transaction' => $transaction, 'row' => $row, 'bill' => $bill,
            'billSummary' => $summary['bills'][$bill->id], 'allocation' => $allocation,
            'receiptReferences' => $receipts->availableReferences($request->user(), [$transaction->id])]);
    }
}
