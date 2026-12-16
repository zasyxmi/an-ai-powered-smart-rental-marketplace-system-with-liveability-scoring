<?php

namespace App\Services;

use App\Models\User;
use App\Notifications\AdminProfileUpdated;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use LogicException;
use SensitiveParameter;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class AdminProfileEditService
{
    public function __construct(private AdminAuditService $audit) {}

    public function revision(User $actor, User $target): string
    {
        return Crypt::encryptString($this->fingerprint($actor, $target));
    }

    /** @return array{changed: bool, notified: bool} */
    public function update(User $actor, User $target, array $fields, string $reason, string $revision, #[SensitiveParameter] string $password): array
    {
        $notified = false;
        try {
            $changed = DB::transaction(function () use ($actor, $target, $fields, $reason, $revision, $password, &$notified): bool {
                $currentActor = User::whereKey($actor->id)->lockForUpdate()->firstOrFail(['id', 'role', 'account_status', 'password']);
                $currentTarget = User::marketplaceAccounts()->whereKey($target->id)->lockForUpdate()
                    ->firstOrFail(['id', 'role', 'account_status', 'name', 'phone', 'updated_at']);
                Gate::forUser($currentActor)->authorize('update', $currentTarget);

                if (strlen($password) > 72 || str_contains($password, "\0") || ! Hash::check($password, $currentActor->password)) {
                    throw ValidationException::withMessages(['current_password' => 'Your administrator password is incorrect.']);
                }

                try {
                    $submittedFingerprint = Crypt::decryptString($revision);
                } catch (DecryptException) {
                    $submittedFingerprint = '';
                }
                if (! hash_equals($this->fingerprint($currentActor, $currentTarget), $submittedFingerprint)) {
                    abort(409);
                }

                $currentTarget->fill(array_intersect_key($fields, array_flip(['name', 'phone'])));
                $after = array_intersect_key($currentTarget->getDirty(), array_flip(['name', 'phone']));
                if ($after === []) {
                    return false;
                }
                $before = array_intersect_key($currentTarget->getRawOriginal(), $after);
                if (! $currentTarget->save()) {
                    throw new LogicException('The account update could not be persisted.');
                }
                $this->audit->profileUpdated($currentActor, $currentTarget, $reason, $before, $after);

                DB::afterCommit(function () use ($currentTarget, &$notified): void {
                    try {
                        $currentTarget->notifyNow(new AdminProfileUpdated);
                        $notified = true;
                    } catch (Throwable) {
                        Log::warning('admin.profile_update_notice_failed', ['target_id' => $currentTarget->id]);
                    }
                });

                return true;
            }, 3);
        } catch (AuthorizationException|ValidationException|HttpExceptionInterface $exception) {
            throw $exception;
        } catch (ModelNotFoundException) {
            abort(404);
        } catch (Throwable) {
            Log::warning('admin.profile_update_failed', ['actor_id' => $actor->id, 'target_id' => $target->id]);
            abort(503);
        }

        return compact('changed', 'notified');
    }

    private function fingerprint(User $actor, User $target): string
    {
        return hash('sha256', json_encode([
            $actor->id, $target->id, $target->role, $target->account_status,
            $target->name, $target->phone, $target->getRawOriginal('updated_at'),
        ], JSON_THROW_ON_ERROR));
    }
}
