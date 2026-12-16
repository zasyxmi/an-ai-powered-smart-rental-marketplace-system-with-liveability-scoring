<?php

namespace App\Http\Controllers;

use App\Exceptions\PaymentTransactionException;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Services\Payments\PaymentVerificationService;
use App\Services\Payments\ReceiptAccessService;
use App\Services\Payments\RentalPaymentCheckoutService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

class RentalPaymentController extends Controller
{
    public function store(Request $request, int $tenancy, int $bill, RentalPaymentCheckoutService $checkout): RedirectResponse
    {
        $request->validate(['confirmed' => ['accepted']]);
        try {
            return redirect()->away($checkout->checkout($request->user(), $tenancy, $bill));
        } catch (PaymentTransactionException|\PDOException $exception) {
            $message = $exception instanceof PaymentTransactionException && $exception->classification === 'payer_profile_incomplete'
                ? 'Please update your account name, email and phone before checkout. No provider request was made.'
                : 'Checkout is unavailable or requires verification. Do not retry an uncertain payment. Review this bill or contact administration.';

            return redirect()->route('tenant.bills.show', ['tenancy' => $tenancy, 'bill' => $bill])->with('error', $message);
        }
    }

    public function returned(Request $request, ReceiptAccessService $receipts): View
    {
        $validator = Validator::make($request->query(), ['order_id' => ['required', 'string', 'size:26', 'regex:/\A[0-9A-HJKMNP-TV-Z]{26}\z/'],
            'billcode' => ['required', 'string', 'regex:/\A[a-zA-Z0-9]{1,128}\z/'], 'status_id' => ['nullable', 'in:1,2,3']]);
        abort_if($validator->fails(), 422, 'Payment return information is missing or invalid.');
        $input = $validator->validated();
        $attempt = PaymentTransaction::where('payer_id', $request->user()->id)->where('transaction_reference', $input['order_id'])
            ->where('provider', 'toyyibpay')->where('environment', 'sandbox')->where('provider_bill_code', $input['billcode'])->firstOrFail();
        abort_unless(hash_equals($attempt->provider_bill_code, $input['billcode']) && hash_equals($attempt->transaction_reference, $input['order_id']), 404);
        $bill = $attempt->rentalBill;
        abort_unless((int) $bill->rental->customer_id === (int) $request->user()->id, 404);

        $settled = $attempt->status === 'successful' && $bill->status === 'paid' && Payment::where('rental_payment_schedule_id', $bill->id)->whereNotNull('verified_provider_payment_id')->exists();

        return view('customer.tenancies.payment-return', ['bill' => $bill, 'attempt' => $attempt, 'settled' => $settled, 'browserFailure' => ($input['status_id'] ?? null) === '3',
            'receiptReferences' => $settled ? $receipts->availableReferences($request->user(), [$attempt->id]) : []]);
    }

    public function verify(Request $request, int $transaction, PaymentVerificationService $verification): RedirectResponse
    {
        $attempt = PaymentTransaction::where('payer_id', $request->user()->id)->whereKey($transaction)->firstOrFail();
        $bill = $attempt->rentalBill;
        abort_unless((int) $bill->rental->customer_id === (int) $request->user()->id, 404);
        try {
            $result = $verification->verify($attempt->id, true);
            $message = match ($result['status']) {
                'verified', 'already_verified' => 'Payment independently verified. This monthly bill is paid.',
                'termination_credit_review' => 'Sandbox payment verified for a period excluded by termination. Review the credit on the settlement page.',
                default => 'Verification requires review or is still pending. Do not start another payment.',
            };
        } catch (PaymentTransactionException|\PDOException) {
            $message = 'Verification is unavailable. The payment remains subject to review; do not pay again.';
        }

        return redirect()->route('tenant.bills.show', ['tenancy' => $bill->rental_id, 'bill' => $bill->id])->with('payment_verification', $message);
    }
}
