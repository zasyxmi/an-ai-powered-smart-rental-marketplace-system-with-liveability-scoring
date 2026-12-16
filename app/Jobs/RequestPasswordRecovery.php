<?php

namespace App\Jobs;

use App\Services\PasswordRecoveryService;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class RequestPasswordRecovery implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(private string $email, private int $requestedAt)
    {
        $this->onConnection('database')->onQueue('password-recovery');
    }

    public function handle(PasswordRecoveryService $recovery): void
    {
        if (now()->timestamp - $this->requestedAt > 300) {
            return;
        }

        try {
            $recovery->request($this->email);
        } catch (Throwable) {
            Log::warning('password_recovery.request_failed', ['source' => 'self_service']);
        }
    }
}
