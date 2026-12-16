<?php

namespace App\Http\Controllers;

use App\Models\PaymentTransaction;
use App\Services\Payments\ReceiptAccessService;
use App\Services\Payments\TenantPaymentHistoryService;
use App\Services\RentalBillSummaryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class TenantPaymentHistoryController extends Controller
{
    public function index(Request $request, TenantPaymentHistoryService $history, ReceiptAccessService $receipts): View
    {
        $filters = $request->validate(['property' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', Rule::in(PaymentTransaction::STATUSES)],
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', Rule::when($request->filled('from'), 'after_or_equal:from')],
            'reference' => ['nullable', 'string', 'max:26', 'regex:/\A[a-zA-Z0-9]*\z/'], 'page' => ['nullable', 'integer', 'between:1,100000']]);
        $query = $history->filtered($request->user(), $filters);
        $transactions = $query->orderByRaw('COALESCE(paid_at, initiated_at) DESC')->orderByDesc('id')->paginate(15)->withQueryString();
        $rows = $transactions->getCollection()->mapWithKeys(fn (PaymentTransaction $transaction) => [$transaction->id => $history->present($transaction)]);
        $properties = DB::table('properties')->join('rental_applications', 'rental_applications.property_id', '=', 'properties.id')
            ->join('rentals', 'rentals.rental_application_id', '=', 'rental_applications.id')
            ->join('rental_payment_schedules', 'rental_payment_schedules.rental_id', '=', 'rentals.id')
            ->join('payment_transactions', 'payment_transactions.rental_bill_id', '=', 'rental_payment_schedules.id')
            ->where('rentals.customer_id', $request->user()->id)->where('payment_transactions.payer_id', $request->user()->id)
            ->select('properties.id', 'properties.title')->distinct()->orderBy('properties.title')->get();

        return view('customer.payments.index', ['transactions' => $transactions, 'rows' => $rows, 'properties' => $properties,
            'filters' => $filters, 'summary' => $history->summary($request->user()), 'statuses' => TenantPaymentHistoryService::LABELS,
            'receiptReferences' => $receipts->availableReferences($request->user(), $transactions->getCollection()->modelKeys())]);
    }

    public function show(Request $request, int $transaction, TenantPaymentHistoryService $history, RentalBillSummaryService $bills, ReceiptAccessService $receipts): View
    {
        $transaction = $history->records($request->user())->whereKey($transaction)->firstOrFail();
        $bill = $transaction->rentalBill;
        $summary = $bills->summarize($bill->rental);
        $receiptReferences = $receipts->availableReferences($request->user(), [$transaction->id]);

        return view('customer.payments.show', ['transaction' => $transaction, 'row' => $history->present($transaction),
            'bill' => $bill, 'billSummary' => $summary['bills'][$bill->id],
            'receiptReferences' => $receiptReferences]);
    }
}
