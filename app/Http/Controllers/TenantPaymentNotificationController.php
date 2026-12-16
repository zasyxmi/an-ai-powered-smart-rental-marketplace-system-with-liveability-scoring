<?php

namespace App\Http\Controllers;

use App\Models\RentalPaymentSchedule;
use App\Notifications\RentalPaymentDueReminder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TenantPaymentNotificationController extends Controller
{
    public function index(Request $request): View
    {
        return view('customer.notifications.index', ['notifications' => $request->user()->notifications()
            ->where('type', RentalPaymentDueReminder::class)->latest()->orderByDesc('id')->paginate(15)]);
    }

    public function read(Request $request, string $notification): RedirectResponse|JsonResponse
    {
        $request->validate(['open' => ['nullable', 'boolean']]);
        $record = $request->user()->notifications()->where('type', RentalPaymentDueReminder::class)->whereKey($notification)->firstOrFail();
        $record->markAsRead();
        $billId = $record->data['bill_id'] ?? null;
        $bill = is_int($billId) ? RentalPaymentSchedule::whereKey($billId)->whereHas('rental', fn ($query) => $query->where('customer_id', $request->user()->id))->first() : null;
        $target = $bill ? route('tenant.bills.show', ['tenancy' => $bill->rental_id, 'bill' => $bill->id], false) : null;
        if ($request->expectsJson()) {
            return response()->json(['read' => true, 'bill_url' => $target]);
        }

        return $request->boolean('open') && $target ? redirect($target) : redirect()->route('tenant.payment-notifications.index');
    }
}
