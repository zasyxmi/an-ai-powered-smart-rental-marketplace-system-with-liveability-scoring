<?php

namespace App\Http\Middleware;

use App\Models\User;

class TenantMiddleware extends EnsureRole
{
    protected function role(): string
    {
        return User::ROLE_TENANT;
    }
}
