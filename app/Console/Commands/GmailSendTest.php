<?php

namespace App\Console\Commands;

use App\Exceptions\GmailApiException;
use App\Services\GmailApiService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('gmail:send-test {--to= : Explicit recipient for one manually confirmed test email}')]
#[Description('Local-only Gmail API send test; no reminders, financial records, or automatic retries')]
class GmailSendTest extends Command
{
    public function handle(GmailApiService $gmail): int
    {
        if (! app()->environment('local')) {
            $this->error('Restricted to local development. No request made.');

            return self::FAILURE;
        }
        $recipient = $this->option('to');
        if (! is_string($recipient) || strlen($recipient) > 254 || ! filter_var($recipient, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $recipient)) {
            $this->error('Provide exactly one valid recipient using --to=recipient@example.com. No request made.');

            return self::FAILURE;
        }
        if (! $gmail->readiness()['ready']) {
            $this->error('Gmail is disabled or its configuration is incomplete. Run gmail:check. No request made.');

            return self::FAILURE;
        }
        if ($this->option('no-interaction') || ! $this->input->isInteractive()) {
            $this->error('Interactive confirmation is required. No request made.');

            return self::FAILURE;
        }
        if (! $this->confirm('Send exactly one Gmail API test email to '.$recipient.'?', false)) {
            $this->line('Cancelled. No request made.');

            return self::FAILURE;
        }
        try {
            $gmail->sendTest($recipient);
        } catch (GmailApiException $exception) {
            $this->error($exception->uncertain
                ? 'Gmail send outcome is uncertain. No retry was made. Check the sender mailbox before considering another test.'
                : 'Gmail test was not confirmed as accepted ['.$exception->classification.']. No retry was made.');

            return self::FAILURE;
        } catch (\Throwable) {
            $this->error('The test could not be confirmed. No retry was made. Check the sender mailbox before considering another test.');

            return self::FAILURE;
        }
        $this->info('Gmail API accepted one test email. Inbox delivery or reading is not confirmed.');

        return self::SUCCESS;
    }
}
