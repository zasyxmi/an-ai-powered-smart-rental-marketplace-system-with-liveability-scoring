<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

abstract class EnsureRole
{
    abstract protected function role(): string;

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()?->role === $this->role(), 403);

        return $next($request);
    }
}
