<?php

namespace Database\Seeders;

use App\Models\Payment;
use App\Models\Rental;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class PaymentSeeder extends DevelopmentSeeder
{
    protected function seed(): void
    {
        if (config('filesystems.disks.local.driver') !== 'local') {
            throw new RuntimeException('Development receipts require the local filesystem disk.');
        }
        foreach (self::applications() as $code => $fixture) {
            if ($fixture['payment'] === null) {
                continue;
            }
            $rental = $this->application($code)->rental;
            if ($code === 'APP-03') {
                $this->seedAttempt($rental, $code.'-RETRY', 'failed');
            }
            $this->seedAttempt($rental, $code.'-INITIAL', $fixture['payment']);
            $paid = $rental->payments()->where('payment_type', 'initial')->where('status', 'paid')
                ->where('amount', (float) $rental->monthly_rent + (float) $rental->deposit_amount)
                ->where('service_fee', $rental->service_fee)->exists();
            if ($fixture['rental'] === 'active' && ! $paid) {
                throw new RuntimeException('Cannot activate unpaid development rental '.$code);
            }
            $rental->forceFill([
                'status' => $paid ? 'active' : 'pending_payment',
                'occupied_slots' => $paid ? $rental->rentalApplication->requested_slots : 0,
                'activated_at' => $paid ? '2026-10-01 09:00:00' : null,
            ])->save();
        }

        foreach (self::listings() as $code => $listing) {
            $property = $this->property($code);
            $active = $property->rentals()->where('rentals.status', 'active')->get();
            foreach ($active as $rental) {
                if (! $rental->payments()->where('payment_type', 'initial')->where('status', 'paid')
                    ->where('total_amount', (float) $rental->monthly_rent + (float) $rental->deposit_amount + (float) $rental->service_fee)->exists()) {
                    throw new RuntimeException('Active rental lacks its required initial payment.');
                }
            }
            $occupied = (int) $active->sum('occupied_slots');
            $reserved = (int) $property->rentalApplications()->whereHas('rental', fn ($query) => $query->where('status', 'pending_payment'))->sum('requested_slots');
            if ($occupied + $reserved > $property->total_slots) {
                throw new RuntimeException('Development fixtures would overbook '.$code);
            }
            $property->forceFill(['occupied_slots' => $occupied, 'reserved_slots' => $reserved])->save();
        }
    }

    private function seedAttempt(Rental $rental, string $key, string $status): void
    {
        $reference = 'DEV-'.$key;
        $paid = $status === 'paid';
        $failed = $status === 'failed';
        $amount = round((float) $rental->monthly_rent + (float) $rental->deposit_amount, 2);
        $total = round($amount + (float) $rental->service_fee, 2);
        $receiptPath = $paid ? 'development-receipts/'.$reference.'.txt' : null;
        if ($paid && ! Storage::disk('local')->put($receiptPath, implode("\n", [
            'DEVELOPMENT MOCK RECEIPT - NOT A REAL PAYMENT',
            'Reference: '.$reference, 'Tenant: '.$rental->tenantProfile->user->name,
            'Property: '.$rental->property->title,
            'First month rent + deposit (MYR): '.number_format($amount, 2, '.', ''),
            'Service fee (MYR): '.$rental->service_fee,
            'Total (MYR): '.number_format($total, 2, '.', ''),
        ]))) {
            throw new RuntimeException('Could not write development receipt.');
        }
        $this->saveFixture(Payment::class, ['payment_reference' => $reference], [
            'rental_id' => $rental->id, 'user_id' => $rental->tenantProfile->user_id,
            'payment_type' => 'initial', 'amount' => $amount, 'service_fee' => $rental->service_fee,
            'total_amount' => $total, 'currency' => 'MYR',
            'billing_period_start' => $rental->start_date, 'billing_period_end' => $rental->start_date->copy()->endOfMonth(),
            'due_date' => $rental->start_date->copy()->subDays(5),
            'status' => $status, 'payment_method' => 'mock_fpx', 'gateway' => 'development_mock',
            'gateway_order_id' => 'MOCK-ORDER-'.$key,
            'gateway_transaction_id' => $status === 'pending' ? null : 'MOCK-TXN-'.$key,
            'gateway_response' => ['mock' => true, 'source' => 'development_mock', 'status' => $status, 'external_request_made' => false],
            'paid_at' => $paid ? '2026-09-25 11:00:00' : null,
            'failed_at' => $failed ? '2026-09-24 10:00:00' : null,
            'failure_reason' => $failed ? 'Simulated bank rejection for development testing.' : null,
            'refunded_amount' => 0, 'refunded_at' => null,
            'receipt_number' => $paid ? 'DEV-RCP-'.$key : null,
            'receipt_path' => $receiptPath, 'receipt_issued_at' => $paid ? '2026-09-25 11:00:00' : null,
        ]);
    }
}
