<?php

namespace App\Jobs;

use App\Models\Rental;
use App\Models\User;
use App\Policies\TenancyTerminationPolicy;
use App\Services\GmailApiService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendTenancyTerminationEmail implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $recipientId, public int $rentalId) {}

    public function handle(GmailApiService $gmail, TenancyTerminationPolicy $policy): void
    {
        $recipient = User::find($this->recipientId);
        $rental = Rental::find($this->rentalId);
        if (! $recipient || ! $rental || ! $policy->participate($recipient, $rental) || config('gmail.enabled') !== true) {
            return;
        }

        try {
            $gmail->sendTenancyTermination($recipient->email);
        } catch (Throwable) {
            Log::warning('Tenancy termination email acceptance could not be confirmed.', ['tenancy_id' => $rental->id]);
        }
    }
}
