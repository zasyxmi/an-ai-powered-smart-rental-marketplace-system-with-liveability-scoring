<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CanonicalLocalHost
{
    /** Keep local browser sessions on the same origin used by provider return URLs. */
    public function handle(Request $request, Closure $next): Response
    {
        $base = config('app.url');
        $parts = is_string($base) ? parse_url($base) : false;
        $hosts = ['localhost', '127.0.0.1'];
        if (app()->environment('local') && $request->isMethod('GET') && ! $request->expectsJson()
            && is_array($parts) && in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            && in_array($parts['host'] ?? '', $hosts, true) && in_array($request->getHost(), $hosts, true)
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['query']) && ! isset($parts['fragment'])
            && in_array($parts['path'] ?? '', ['', '/'], true)
            && $request->getPort() === ($parts['port'] ?? ($parts['scheme'] === 'https' ? 443 : 80))
            && $request->getHost() !== $parts['host']) {
            return redirect()->to(rtrim($base, '/').$request->getRequestUri())->header('Cache-Control', 'no-store, private');
        }

        return $next($request);
    }
}
