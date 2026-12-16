<?php

namespace App\Http\Middleware;

use App\Models\User;

class AdminMiddleware extends EnsureRole
{
    protected function role(): string
    {
        return User::ROLE_ADMIN;
    }
}
