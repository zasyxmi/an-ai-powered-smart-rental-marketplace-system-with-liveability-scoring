<?php

namespace App\Console\Commands;

use App\Services\GmailApiService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('gmail:check')]
#[Description('Local read-only Gmail configuration readiness; no Google request and no credential values')]
class GmailReadiness extends Command
{
    public function handle(GmailApiService $gmail): int
    {
        if (! app()->environment('local')) {
            $this->error('Restricted to local development.');

            return self::FAILURE;
        }
        $result = $gmail->readiness();
        $this->line('Gmail enabled: '.($result['enabled'] ? 'yes' : 'no'));
        $this->line('Configuration ready: '.($result['ready'] ? 'yes' : 'no'));
        $this->line('Required scope: '.GmailApiService::SCOPE);
        $this->line('Configuration issues: '.($result['issues'] === [] ? 'none' : implode(', ', $result['issues'])));
        $this->line('No OAuth or Gmail API request was made. Credentials and sender identity were not displayed.');

        return $result['ready'] ? self::SUCCESS : self::FAILURE;
    }
}
