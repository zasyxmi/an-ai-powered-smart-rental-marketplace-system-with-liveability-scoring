<?php

use App\Http\Middleware\AdminMiddleware;
use App\Http\Middleware\CanonicalLocalHost;
use App\Http\Middleware\EnsureActiveAccount;
use App\Http\Middleware\EnsureCurrentAccountSession;
use App\Http\Middleware\LandlordMiddleware;
use App\Http\Middleware\TenantMiddleware;
use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::middleware('throttle:toyyibpay-callback')->group(base_path('routes/payments.php'));
        },
    )
    ->withBroadcasting(__DIR__.'/../routes/channels.php', ['middleware' => ['web', 'auth', 'active', 'verified', 'throttle:60,1']])
    ->booted(function (Application $app): void {
        /** Laravel exempts broadcasting auth by default; this session endpoint requires CSRF. */
        $app['events']->listen(RouteMatched::class, function (RouteMatched $event): void {
            $route = $event->route;
            if ($route->uri() === 'broadcasting/auth') {
                $action = $route->getAction();
                $action['excluded_middleware'] = array_values(array_diff($route->excludedMiddleware(), [PreventRequestForgery::class]));
                $route->setAction($action);
            }
        });
    })
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prependToGroup('web', CanonicalLocalHost::class);
        $middleware->appendToGroup('web', [EnsureCurrentAccountSession::class, AuthenticateSession::class]);
        $middleware->preventRequestForgery(except: ['payments/toyyibpay/callback']);
        $middleware->trimStrings(except: [static fn (Request $request): bool => $request->is('payments/toyyibpay/callback', 'tenant/conversations/*/messages', 'landlord/conversations/*/messages')]);
        $middleware->alias([
            'active' => EnsureActiveAccount::class,
            'tenant' => TenantMiddleware::class,
            'landlord' => LandlordMiddleware::class,
            'admin' => AdminMiddleware::class,
        ]);
        $middleware->redirectGuestsTo(fn (Request $request): string => route($request->is('admin/*') ? 'admin.login' : 'login'));
        $middleware->redirectUsersTo(fn (Request $request): string => route('dashboard'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (Throwable $error, Request $request): JsonResponse|Response|null {
            $adminRequest = $request->is('admin/*') || ($request->routeIs('logout') && $request->user()?->role === User::ROLE_ADMIN);
            if ($adminRequest && ! $request->expectsJson()
                && ! $error instanceof AuthenticationException && ! $error instanceof ValidationException) {
                $status = $error instanceof HttpExceptionInterface ? $error->getStatusCode() : 503;

                return response()->view('errors.admin', ['status' => $status], $status, $error instanceof HttpExceptionInterface ? $error->getHeaders() : []);
            }
            if (! $request->expectsJson() || (! $adminRequest && ! $request->is('tenant/conversations*', 'landlord/conversations*'))) {
                return null;
            }
            if ($error instanceof ValidationException) {
                return response()->json(['message' => 'Please check the submitted information.', 'errors' => $error->errors()], 422);
            }
            $status = $error instanceof AuthenticationException ? 401
                : ($error instanceof HttpExceptionInterface ? $error->getStatusCode() : 503);
            if ($adminRequest) {
                return response()->json(['message' => match ($status) {
                    401 => 'Please sign in to continue.', 403 => 'Access denied.', 404 => 'Page not found.',
                    419 => 'Your session has expired. Refresh this page.', 429 => 'Too many requests. Please try again later.',
                    default => 'The admin portal is temporarily unavailable.',
                }], $status, $error instanceof HttpExceptionInterface ? $error->getHeaders() : []);
            }
            $message = match ($status) {
                401 => 'Your session has expired. Please sign in again.', 403, 404 => 'This conversation is unavailable.',
                409 => 'This conversation is closed or unavailable for new messages.', 419 => 'Your session has expired. Refresh this page before sending.',
                429 => 'Too many requests. Please wait before trying again.', default => 'Chat is temporarily unavailable. Refresh before trying again.',
            };

            $headers = $error instanceof HttpExceptionInterface ? $error->getHeaders() : [];

            return response()->json(['success' => false, 'message' => $message], $status, $headers);
        });
        $exceptions->dontFlash(['otp', 'recovery_token']);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
