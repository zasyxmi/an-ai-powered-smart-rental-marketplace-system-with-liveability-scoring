<?php

namespace App\Console\Commands;

use App\Models\Rental;
use App\Models\TenancyTermination;
use App\Services\TenancyTerminationNotifications;
use App\Services\TenancyTerminationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

class ProcessTenancyTerminations extends Command
{
    protected $signature = 'tenancies:process-terminations {--apply : Finalize eligible handovers and send expiry reminders}';

    protected $description = 'Preview eligible termination handovers and upcoming tenancy expiry reminders';

    public function handle(TenancyTerminationService $workflow, TenancyTerminationNotifications $notifications): int
    {
        if (! Schema::hasTable('tenancy_terminations')) {
            $this->warn('The tenancy termination migration is required.');

            return self::FAILURE;
        }
        $apply = $this->option('apply');
        $eligible = TenancyTermination::where('status', 'awaiting_handover')->whereDate('effective_date', '<=', $workflow->today())
            ->whereNotNull('tenant_accepted_at')->whereNotNull('landlord_accepted_at')
            ->whereNotNull('tenant_handover_at')->whereNotNull('landlord_handover_at');
        $expiries = Rental::where('status', 'active')->whereNotNull('activated_at')->whereNotNull('customer_accepted_at')
            ->whereBetween('end_date', [$workflow->today(), now('Asia/Kuala_Lumpur')->addDays(7)->toDateString()]);
        $this->info($eligible->count().' handovers to evaluate and '.$expiries->count().' tenancies approaching expiry.');
        if (! $apply) {
            return self::SUCCESS;
        }

        $failures = 0;
        foreach ($eligible->lazyById(50) as $termination) {
            try {
                $workflow->finalizeScheduled($termination->id);
            } catch (Throwable) {
                $failures++;
                Log::warning('Tenancy termination needs operational review.', ['termination_id' => $termination->id]);
            }
        }
        foreach ($expiries->with(['customer', 'landlord'])->lazyById(50) as $rental) {
            $notifications->expiry($rental);
        }

        return $failures ? self::FAILURE : self::SUCCESS;
    }
}
