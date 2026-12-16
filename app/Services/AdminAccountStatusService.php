<?php

namespace App\Services;

use App\Models\User;
use App\Notifications\AdminAccountStatusChanged;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use SensitiveParameter;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class AdminAccountStatusService
{
    public function __construct(private AdminAuditService $audit, private AccountAuthenticationRevocation $authentication) {}

    public function change(User $actor, User $target, string $action, string $version, string $reason, #[SensitiveParameter] string $password): bool
    {
        $notified = false;
        try {
            DB::transaction(function () use ($actor, $target, $action, $version, $reason, $password, &$notified): void {
                $admin = User::query()->lockForUpdate()->findOrFail($actor->id);
                $user = User::marketplaceAccounts()->lockForUpdate()->findOrFail($target->id);
                Gate::forUser($admin)->authorize('manageAccountStatus', $user);
                if (strlen($password) > 72 || str_contains($password, "\0") || ! Hash::check($password, $admin->password)) {
                    throw ValidationException::withMessages(['current_password' => 'Your administrator password is incorrect.']);
                }

                [$before, $after] = $action === 'suspend' ? ['active', 'suspended'] : ['suspended', 'active'];
                abort_unless($user->account_status === $before && hash_equals($this->version($user), $version), 409,
                    'The account changed. Reopen the confirmation before trying again.');
                abort_unless($this->audit->available(), 503, 'Account status audit storage is unavailable.');

                if (! $user->forceFill([
                    'account_status' => $after,
                    'session_epoch' => Str::random(40),
                    'remember_token' => Str::random(60),
                ])->save()) {
                    throw new LogicException('The account status could not be saved.');
                }

                $this->authentication->broker()->deleteToken($user);
                $this->authentication->revokeDatabaseSessions($user);
                $this->audit->accountStatusChanged($admin, $user, $reason, $before, $after);

                DB::afterCommit(function () use ($user, $after, &$notified): void {
                    try {
                        $user->notifyNow(new AdminAccountStatusChanged($after));
                        $notified = true;
                    } catch (Throwable) {
                        Log::warning('admin.account_status_notice_failed', ['target_id' => $user->id]);
                    }
                });
            }, 3);
        } catch (AuthorizationException|ValidationException|HttpExceptionInterface $exception) {
            throw $exception;
        } catch (Throwable) {
            Log::warning('admin.account_status_change_failed', ['actor_id' => $actor->id, 'target_id' => $target->id]);
            abort(503);
        }

        return $notified;
    }

    public function version(User $target): string
    {
        return hash('sha256', $target->id.'|'.$target->account_status.'|'.$target->session_epoch);
    }
}
