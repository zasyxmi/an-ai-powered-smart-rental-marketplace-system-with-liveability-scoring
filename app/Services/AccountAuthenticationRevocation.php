<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Auth\Passwords\DatabaseTokenRepository;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use LogicException;

class AccountAuthenticationRevocation
{
    public function broker(): PasswordBroker
    {
        $broker = Password::broker('users');
        $repository = $broker->getRepository();
        if (! $repository instanceof DatabaseTokenRepository || $repository->getConnection() !== DB::connection()) {
            throw new LogicException('Transactional database reset tokens are required.');
        }

        return $broker;
    }

    public function revokeDatabaseSessions(User $user): void
    {
        if (config('session.driver') !== 'database' || DB::connection(config('session.connection')) !== DB::connection()) {
            throw new LogicException('Transactional database sessions are required.');
        }
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Session revocation requires the account transaction.');
        }

        DB::table(config('session.table'))->where('user_id', $user->id)->delete();
    }
}
