<?php

namespace App\Http\Middleware;

use App\Models\User;

class LandlordMiddleware extends EnsureRole
{
    protected function role(): string
    {
        return User::ROLE_LANDLORD;
    }
}
