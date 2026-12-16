<?php

namespace App\Providers;

use App\Contracts\Payments\PaymentGatewayInterface;
use App\Http\Middleware\EnsureCurrentAccountSession;
use App\Models\User;
use App\Policies\TenancyTerminationPolicy;
use App\Policies\UserPolicy;
use App\Services\ChatReadService;
use App\Services\Payments\ToyyibPayPaymentGateway;
use App\Services\RentalApplicationNotificationService;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(PaymentGatewayInterface::class, ToyyibPayPaymentGateway::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::define('monitorApplications', [UserPolicy::class, 'viewAny']);
        Gate::define('monitorTerminations', [TenancyTerminationPolicy::class, 'monitor']);
        Gate::define('monitorTenancies', [UserPolicy::class, 'viewAny']);
        Gate::define('monitorPayments', [UserPolicy::class, 'viewAny']);
        Gate::define('viewApiMonitoring', [UserPolicy::class, 'viewAny']);
        Gate::define('viewAnalytics', [UserPolicy::class, 'viewAny']);
        Gate::define('exportAnalytics', [UserPolicy::class, 'viewAny']);
        Event::listen(Login::class, function (Login $event): void {
            if ($event->guard === 'web' && $event->user instanceof User && request()->hasSession()) {
                request()->session()->put(EnsureCurrentAccountSession::SESSION_KEY, (string) $event->user->session_epoch);
            }
        });
        RateLimiter::for('profile-password', fn (Request $request): Limit => Limit::perMinute(5)->by('profile-password:'.$request->user()->id));
        View::composer('partials.chat-navigation', function (\Illuminate\View\View $view): void {
            $view->with('chatUnreadTotal', app(ChatReadService::class)->total(auth()->user()));
        });
        RateLimiter::for('chat-read', fn (Request $request): Limit => Limit::perMinute(120)->by('chat-read:'.$request->user()->id));
        RateLimiter::for('chat-messages', fn (Request $request): Limit => Limit::perMinute(max(1, min(60, (int) config('chat.messages_per_minute', 20))))
            ->by('chat-messages:'.$request->user()->id));
        View::composer('partials.landlord-navigation', function (\Illuminate\View\View $view): void {
            $view->with('workspaceUnseen', app(RentalApplicationNotificationService::class)->unseenCount(auth()->user()));
        });
        View::composer('partials.payment-reminder-bell', function (\Illuminate\View\View $view): void {
            $user = auth()->user();
            $query = app(RentalApplicationNotificationService::class)->visible($user);
            $view->with('paymentReminderUnread', (clone $query)->whereNull('read_at')->count());
            $view->with('recentPaymentReminders', $query->latest()->orderByDesc('id')->limit(5)->get(['id', 'type', 'data', 'read_at', 'created_at']));
        });
        RateLimiter::for('toyyibpay-callback', fn (Request $request): Limit => Limit::perMinute(60)->by('toyyibpay-callback:'.hash('sha256', $request->ip())));
        RateLimiter::for('payment-verification', fn (Request $request): Limit => Limit::perMinute(3)->by('payment-verification:'.$request->user()->id));
        RateLimiter::for('receipt-download', fn (Request $request): Limit => Limit::perMinute(10)->by('receipt-download:'.$request->user()->id)
            ->response(fn (Request $request, array $headers) => response('Too many receipt requests. Please try again shortly.', 429,
                ['Cache-Control' => 'private, no-store, max-age=0', 'Pragma' => 'no-cache', 'X-Content-Type-Options' => 'nosniff'] + $headers)));
        RateLimiter::for('rental-checkout', fn (Request $request): Limit => Limit::perMinute(max(1, min(10, (int) config('payment.checkout_per_minute', 3))))->by('rental-checkout:'.$request->user()->id));
        RateLimiter::for('ask-ai', function (Request $request): array {
            $key = $request->user() ? 'user:'.$request->user()->id : 'guest:'.hash('sha256', $request->ip());
            $response = fn () => response()->json(['success' => false, 'message' => 'Too many questions. Please wait before trying again.'], 429);

            return [Limit::perMinute(max(1, min(10, (int) config($request->user() ? 'ask-ai.tenant_per_minute' : 'ask-ai.guest_per_minute'))))->by('ask-ai:'.$key)->response($response),
                Limit::perMinute(max(1, min(100, (int) config('ask-ai.application_per_minute'))))->by('ask-ai:application')->response($response)];
        });
        RateLimiter::for('customer-nearby', fn (Request $request): array => [
            Limit::perMinute((int) config('google-maps.exploration.per_minute'))->by('customer-nearby-minute:'.$request->user()->id),
            Limit::perHour((int) config('google-maps.exploration.per_hour'))->by('customer-nearby-hour:'.$request->user()->id),
        ]);
        RateLimiter::for('nearby-detection', fn (Request $request): Limit => Limit::perMinute(3)->by('nearby-user:'.$request->user()->id));
        RateLimiter::for('login-ip', fn (Request $request): Limit => Limit::perMinute(30)->by('login-ip:'.$request->ip()));
        RateLimiter::for('password-recovery', function (Request $request): array {
            $email = $request->input('email');
            $emailKey = hash('sha256', is_string($email) ? mb_strtolower(trim($email)) : '');

            return [
                Limit::perMinute(5)->by('recovery-ip:'.$request->ip()),
                Limit::perHour(3)->by('recovery-address:'.$emailKey),
            ];
        });
        RateLimiter::for('otp-resend', fn (Request $request): Limit => Limit::perMinute(10)->by('otp-resend-ip:'.$request->ip()));
        RateLimiter::for('otp-verify', fn (Request $request): Limit => Limit::perMinute(30)->by('otp-verify:'.$request->user()->id.'|'.$request->ip()));
    }
}
