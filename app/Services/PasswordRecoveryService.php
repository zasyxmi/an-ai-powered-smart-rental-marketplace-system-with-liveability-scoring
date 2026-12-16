<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Throwable;

class PasswordRecoveryService
{
    public function __construct(private GmailApiService $gmail, private AdminAuditService $audit, private AccountAuthenticationRevocation $authentication) {}

    public function request(string $email, ?User $admin = null, #[\SensitiveParameter] ?string $confirmation = null, ?string $reason = null, ?int $targetId = null): bool
    {
        return DB::transaction(function () use ($email, $admin, $confirmation, $reason, $targetId): bool {
            if ($admin) {
                $admin = User::query()->lockForUpdate()->findOrFail($admin->id);
            }

            $user = $this->eligibleAccount($email);
            if ($admin) {
                abort_unless($user && $user->id === $targetId, 403);
                Gate::forUser($admin)->authorize('requestPasswordRecovery', $user);
                if (! Hash::check($confirmation, $admin->password)) {
                    throw ValidationException::withMessages(['current_password' => 'The current password is incorrect.']);
                }
                abort_unless($this->audit->available(), 503, 'Password recovery audit storage is unavailable.');
            }

            if (! $user) {
                return false;
            }

            $broker = $this->authentication->broker();
            if ($broker->getRepository()->recentlyCreatedToken($user)) {
                return false;
            }

            $origin = rtrim((string) config('app.url'), '/');
            $parts = parse_url($origin);
            if (! isset($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
                || (($parts['scheme'] ?? null) !== 'https' && ! (app()->environment('local', 'testing')
                    && ($parts['scheme'] ?? null) === 'http' && in_array($parts['host'], ['localhost', '127.0.0.1', '[::1]'], true)))) {
                throw new LogicException('The password recovery origin is unavailable.');
            }

            if (! $this->gmail->readiness()['ready']) {
                throw new LogicException('The password recovery mail transport is unavailable.');
            }

            $link = $origin.route('password.reset', [], false).'#'.http_build_query([
                'email' => $user->email, 'token' => $broker->createToken($user),
            ]);
            if ($admin) {
                $this->audit->passwordRecoveryRequested($admin, $user, $reason);
            }

            $source = $admin ? 'admin_assisted' : 'self_service';
            DB::afterCommit(function () use ($user, $source, $link): void {
                Log::info('password_recovery.issued', ['user_id' => $user->id, 'source' => $source]);
                $this->notify($user, $source, $link);
            });

            return true;
        });
    }

    public function reset(string $email, #[\SensitiveParameter] string $token, #[\SensitiveParameter] string $password): bool
    {
        return DB::transaction(function () use ($email, $token, $password): bool {
            $user = $this->eligibleAccount($email);
            $broker = $this->authentication->broker();
            if (! $user || ! $broker->tokenExists($user, $token)) {
                return false;
            }

            if (! $user->forceFill(['password' => Hash::make($password), 'remember_token' => Str::random(60)])->save()) {
                throw new LogicException('The password could not be saved.');
            }
            $broker->deleteToken($user);
            $this->authentication->revokeDatabaseSessions($user);

            DB::afterCommit(function () use ($user): void {
                Log::info('password_recovery.completed', ['user_id' => $user->id]);
                $this->notify($user, 'completed');
            });

            return true;
        });
    }

    private function eligibleAccount(string $email): ?User
    {
        return User::query()->marketplaceAccounts()->where('email', $email)->where('account_status', 'active')
            ->whereNotNull('email_verified_at')->lockForUpdate()->first();
    }

    private function notify(User $user, string $source, #[\SensitiveParameter] ?string $link = null): void
    {
        try {
            $this->gmail->sendPasswordRecovery($user->email, $source, $link, (int) config('auth.passwords.users.expire'));
            Log::info('password_recovery.email_accepted', ['user_id' => $user->id, 'source' => $source]);
        } catch (Throwable) {
            Log::warning('password_recovery.email_unconfirmed', ['user_id' => $user->id, 'source' => $source]);
        }
    }
}
