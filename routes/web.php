<?php

use App\Http\Controllers\Admin\AnalyticsController;
use App\Http\Controllers\Admin\ApiMonitoringController;
use App\Http\Controllers\Admin\PaymentMonitoringController;
use App\Http\Controllers\Admin\PropertyManagementController;
use App\Http\Controllers\Admin\RentalMonitoringController;
use App\Http\Controllers\Admin\TenancyTerminationMonitoringController;
use App\Http\Controllers\Admin\UserAccountStatusController;
use App\Http\Controllers\Admin\UserManagementController;
use App\Http\Controllers\Admin\UserPasswordRecoveryController;
use App\Http\Controllers\Admin\UserProfileController;
use App\Http\Controllers\ApplicationConversationController;
use App\Http\Controllers\AskAIController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\EmailOtpController;
use App\Http\Controllers\Auth\EmailVerificationNoticeController;
use App\Http\Controllers\Auth\PasswordRecoveryController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\ChatMessageController;
use App\Http\Controllers\ChatReadController;
use App\Http\Controllers\CustomerApplicationController;
use App\Http\Controllers\CustomerNearbyFacilityController;
use App\Http\Controllers\CustomerTenancyController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Landlord\NearbyFacilityController;
use App\Http\Controllers\Landlord\PropertyController;
use App\Http\Controllers\Landlord\RentCollectionController;
use App\Http\Controllers\Landlord\TenancyController;
use App\Http\Controllers\Landlord\TenancyManagementController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PublicPropertyController;
use App\Http\Controllers\ReceiptDownloadController;
use App\Http\Controllers\RentalApplicationController;
use App\Http\Controllers\RentalPaymentController;
use App\Http\Controllers\TenancyAgreementController;
use App\Http\Controllers\TenancyTerminationController;
use App\Http\Controllers\TenantPaymentHistoryController;
use App\Http\Controllers\TenantPaymentNotificationController;
use App\Services\AdminAnalyticsService;
use Illuminate\Support\Facades\Route;

Route::view('/', 'home')->name('home');
Route::get('/properties', [PublicPropertyController::class, 'index'])->name('properties.index');
Route::post('/properties/{property}/ask-ai', AskAIController::class)->whereNumber('property')->middleware('throttle:ask-ai')->block(200, 200)->name('properties.ask-ai');
Route::post('/properties/{property}/ask-ai/reset', [AskAIController::class, 'reset'])->whereNumber('property')->middleware('throttle:ask-ai')->block(200, 200)->name('properties.ask-ai.reset');
Route::get('/properties/{property}', [PublicPropertyController::class, 'show'])->name('properties.show');
Route::get('/properties/{property}/apply', [PublicPropertyController::class, 'apply'])
    ->middleware(['auth', 'active', 'tenant', 'verified'])->name('properties.apply');
Route::post('/properties/{property}/apply', [RentalApplicationController::class, 'store'])->middleware(['auth', 'active', 'tenant', 'verified'])->name('properties.apply.store');
Route::post('/properties/{property}/nearby-facilities', CustomerNearbyFacilityController::class)
    ->middleware(['auth', 'active', 'tenant', 'verified', 'throttle:customer-nearby'])->name('properties.nearby.detect');

Route::middleware('guest')->group(function (): void {
    Route::get('/register', [RegisteredUserController::class, 'create'])->name('register');
    Route::post('/register', [RegisteredUserController::class, 'store'])->name('register.store');
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::get('/forgot-password', [PasswordRecoveryController::class, 'forgot'])->name('password.request');
    Route::post('/forgot-password', [PasswordRecoveryController::class, 'send'])->middleware('throttle:password-recovery')->name('password.email');
    Route::get('/reset-password', [PasswordRecoveryController::class, 'form'])->name('password.reset');
    Route::post('/reset-password', [PasswordRecoveryController::class, 'update'])->middleware('throttle:10,1,password-reset')->name('password.update');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])->middleware('throttle:login-ip')->name('login.store');
    Route::get('/admin/login', [AuthenticatedSessionController::class, 'createAdmin'])->name('admin.login');
    Route::post('/admin/login', [AuthenticatedSessionController::class, 'storeAdmin'])->middleware('throttle:login-ip')->name('admin.login.store');
});

Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->middleware('auth')->name('logout');

Route::middleware(['auth', 'active'])->group(function (): void {
    foreach (['tenant', 'landlord'] as $role) {
        Route::middleware([$role, 'verified'])->prefix($role)->name($role.'.')->group(function (): void {
            Route::get('tenancies/{tenancy}/terminations', [TenancyTerminationController::class, 'index'])->whereNumber('tenancy')->name('terminations.index');
            Route::post('tenancies/{tenancy}/terminations', [TenancyTerminationController::class, 'store'])->whereNumber('tenancy')->middleware('throttle:12,1')->name('terminations.store');
            Route::get('tenancies/{tenancy}/terminations/{termination}', [TenancyTerminationController::class, 'show'])->whereNumber(['tenancy', 'termination'])->name('terminations.show');
            Route::post('tenancies/{tenancy}/terminations/{termination}', [TenancyTerminationController::class, 'update'])->whereNumber(['tenancy', 'termination'])->middleware('throttle:20,1')->name('terminations.update');
            Route::get('tenancies/{tenancy}/terminations/{termination}/statement', [TenancyTerminationController::class, 'download'])->whereNumber(['tenancy', 'termination'])->middleware('throttle:10,1')->name('terminations.statement');
            Route::post('termination-notifications/{notification}', [TenancyTerminationController::class, 'notification'])->whereUuid('notification')->name('terminations.notification');
            Route::get('profile', [ProfileController::class, 'edit'])->name('profile.edit');
            Route::patch('profile/admin-updates/{notification}/read', [ProfileController::class, 'acknowledgeAdminUpdate'])->whereUuid('notification')->name('profile.admin-update.read');
            Route::patch('profile', [ProfileController::class, 'update'])->middleware('throttle:20,1')->name('profile.update');
            Route::put('profile/password', [ProfileController::class, 'password'])->middleware('throttle:profile-password')->name('profile.password');
            Route::post('profile/photo', [ProfileController::class, 'photo'])->middleware('throttle:10,1')->name('profile.photo');
            Route::delete('profile/photo', [ProfileController::class, 'removePhoto'])->middleware('throttle:10,1')->name('profile.photo.remove');
            Route::get('profile/photos/{user}', [ProfileController::class, 'image'])->whereNumber('user')->name('profile.photo.show');
            Route::get('conversations', [ApplicationConversationController::class, 'index'])->name('conversations.index');
            Route::get('conversations/unread', [ChatReadController::class, 'unread'])->middleware('throttle:chat-read')->name('conversations.unread');
            Route::get('conversations/{thread}/reads', [ChatReadController::class, 'index'])->whereNumber('thread')->middleware('throttle:chat-read')->name('conversations.reads.index');
            Route::post('conversations/{thread}/reads', [ChatReadController::class, 'store'])->whereNumber('thread')->middleware('throttle:chat-read')->name('conversations.reads.store');
            Route::get('conversations/{thread}', [ApplicationConversationController::class, 'show'])->whereNumber('thread')->name('conversations.show');
            Route::post('conversations/{thread}/messages', [ChatMessageController::class, 'store'])->whereNumber('thread')->middleware('throttle:chat-messages')->name('conversations.messages.store');
            Route::post('applications/{application}/conversation', [ApplicationConversationController::class, 'store'])->whereNumber('application')->middleware('throttle:20,1')->name('conversations.store');
        });
    }
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/email/verify', EmailVerificationNoticeController::class)->name('verification.notice');
    Route::post('/email/verify', [EmailOtpController::class, 'verify'])->middleware('throttle:otp-verify')->name('verification.verify');
    Route::post('/email/verification-notification', [EmailOtpController::class, 'resend'])->middleware('throttle:otp-resend')->name('verification.send');
    Route::get('/tenant/applications', [CustomerApplicationController::class, 'index'])->middleware(['tenant', 'verified'])->name('tenant.applications.index');
    Route::get('/tenant/applications/{application}', [CustomerApplicationController::class, 'show'])->whereNumber('application')->middleware(['tenant', 'verified'])->name('tenant.applications.show');
    Route::get('/tenant/agreements', [TenancyAgreementController::class, 'index'])->middleware(['tenant', 'verified'])->name('agreements.index');
    Route::get('/agreements/{agreement}', [TenancyAgreementController::class, 'show'])->whereNumber('agreement')->middleware('verified')->name('agreements.show');
    Route::patch('/agreements/{agreement}', [TenancyAgreementController::class, 'update'])->whereNumber('agreement')->middleware(['tenant', 'verified'])->name('agreements.update');
    Route::get('/tenant/tenancies', [CustomerTenancyController::class, 'index'])->middleware(['tenant', 'verified'])->name('tenant.tenancies.index');
    Route::get('/tenant/payment-notifications', [TenantPaymentNotificationController::class, 'index'])->middleware(['tenant', 'verified'])->name('tenant.payment-notifications.index');
    Route::patch('/tenant/payment-notifications/{notification}', [TenantPaymentNotificationController::class, 'read'])->whereUuid('notification')->middleware(['tenant', 'verified'])->name('tenant.payment-notifications.read');
    Route::get('/tenant/tenancies/{tenancy}', [CustomerTenancyController::class, 'show'])->whereNumber('tenancy')->middleware(['tenant', 'verified'])->name('tenant.tenancies.show');
    Route::get('/tenant/tenancies/{tenancy}/bills/{bill}', [CustomerTenancyController::class, 'bill'])->whereNumber(['tenancy', 'bill'])->middleware(['tenant', 'verified'])->name('tenant.bills.show');
    Route::post('/tenant/tenancies/{tenancy}/bills/{bill}/checkout', [RentalPaymentController::class, 'store'])->whereNumber(['tenancy', 'bill'])->middleware(['tenant', 'verified', 'throttle:rental-checkout'])->name('tenant.bills.checkout');
    Route::get('/tenant/payments/return', [RentalPaymentController::class, 'returned'])->middleware(['tenant', 'verified'])->name('tenant.payments.return');
    Route::get('/tenant/payment-history', [TenantPaymentHistoryController::class, 'index'])->middleware(['tenant', 'verified'])->name('tenant.payment-history.index');
    Route::get('/tenant/payments/{transaction}/receipt', ReceiptDownloadController::class)->whereNumber('transaction')->middleware(['tenant', 'verified', 'throttle:receipt-download'])->name('tenant.payments.receipt');
    Route::get('/tenant/payment-history/{transaction}', [TenantPaymentHistoryController::class, 'show'])->whereNumber('transaction')->middleware(['tenant', 'verified'])->name('tenant.payment-history.show');
    Route::post('/tenant/payments/{transaction}/verify', [RentalPaymentController::class, 'verify'])->whereNumber('transaction')->middleware(['tenant', 'verified', 'throttle:payment-verification'])->name('tenant.payments.verify');
    Route::get('/tenant/dashboard', [DashboardController::class, 'tenant'])->middleware(['tenant', 'verified'])->name('tenant.dashboard');
    Route::get('/landlord/dashboard', [DashboardController::class, 'landlord'])->middleware(['landlord', 'verified'])->name('landlord.dashboard');
    Route::middleware(['landlord', 'verified'])->prefix('landlord')->name('landlord.')->group(function (): void {
        Route::get('payments/{transaction}/receipt', ReceiptDownloadController::class)->whereNumber('transaction')->middleware('throttle:receipt-download')->name('payments.receipt');
        Route::get('rent-collection', [RentCollectionController::class, 'index'])->name('rent-collection.index');
        Route::get('rent-collection/transactions/{transaction}', [RentCollectionController::class, 'show'])->whereNumber('transaction')->name('rent-collection.show');
        Route::get('applications/{application}/tenancy', [TenancyController::class, 'create'])->whereNumber('application')->name('tenancies.create');
        Route::post('applications/{application}/tenancy/preview', [TenancyController::class, 'create'])->whereNumber('application')->name('tenancies.preview');
        Route::post('applications/{application}/tenancy', [TenancyController::class, 'store'])->whereNumber('application')->name('tenancies.store');
        Route::get('tenancies', [TenancyManagementController::class, 'index'])->name('tenancies.index');
        Route::get('tenancies/{tenancy}', [TenancyManagementController::class, 'show'])->whereNumber('tenancy')->name('tenancies.show');
        Route::get('applications', [App\Http\Controllers\Landlord\RentalApplicationController::class, 'index'])->name('applications.index');
        Route::get('applications/{application}', [App\Http\Controllers\Landlord\RentalApplicationController::class, 'show'])->whereNumber('application')->name('applications.show');
        Route::patch('applications/{application}', [App\Http\Controllers\Landlord\RentalApplicationController::class, 'update'])->whereNumber('application')->name('applications.update');
        Route::resource('properties', PropertyController::class);
        Route::post('properties/{property}/nearby-facilities', NearbyFacilityController::class)
            ->middleware('throttle:nearby-detection')->name('properties.nearby.detect');
        Route::patch('properties/{property}/status', [PropertyController::class, 'status'])->name('properties.status');
        Route::patch('properties/{property}/images/order', [PropertyController::class, 'reorder'])->name('properties.images.order');
        Route::patch('properties/{property}/images/{image}/cover', [PropertyController::class, 'cover'])->whereNumber('image')->name('properties.images.cover');
        Route::delete('properties/{property}/images/{image}', [PropertyController::class, 'removeImage'])->whereNumber('image')->name('properties.images.destroy');
    });
    Route::prefix('admin')->name('admin.')->middleware('admin')->group(function (): void {
        Route::get('tenancy-terminations', [TenancyTerminationMonitoringController::class, 'index'])->name('terminations.index');
        Route::get('tenancy-terminations/{termination}', [TenancyTerminationMonitoringController::class, 'show'])->whereNumber('termination')->name('terminations.show');
        Route::get('api-monitoring', [ApiMonitoringController::class, 'index'])->name('api-monitoring.index');
        Route::get('api-monitoring/logs', [ApiMonitoringController::class, 'logs'])->name('api-monitoring.logs');
        Route::get('api-monitoring/logs/{log}', [ApiMonitoringController::class, 'show'])->whereNumber('log')->name('api-monitoring.show');
        Route::get('analytics', [AnalyticsController::class, 'index'])->name('analytics.index');
        Route::get('analytics/{type}', [AnalyticsController::class, 'index'])
            ->whereIn('type', ['users', 'properties', 'rentals', 'financial'])->name('analytics.section');
        Route::get('reports', [AnalyticsController::class, 'reports'])->name('reports.index');
        Route::post('reports/{type}/{format}', [AnalyticsController::class, 'export'])
            ->whereIn('type', array_keys(AdminAnalyticsService::REPORTS))->whereIn('format', ['csv', 'pdf'])
            ->middleware('throttle:5,1,admin-report-export')->name('reports.export');
        Route::prefix('payments')->name('payments.')->controller(PaymentMonitoringController::class)->group(function (): void {
            Route::get('/', 'overview')->name('index');
            Route::get('transactions', 'transactions')->name('transactions.index');
            Route::get('transactions/{transaction}', 'transaction')->whereNumber('transaction')->name('transactions.show');
            Route::get('bills', 'bills')->name('bills.index');
            Route::get('bills/{bill}', 'bill')->whereNumber('bill')->name('bills.show');
            Route::get('reminders', 'reminders')->name('reminders.index');
        });
        Route::get('applications', [RentalMonitoringController::class, 'applications'])->name('applications.index');
        Route::get('applications/{application}', [RentalMonitoringController::class, 'application'])->whereNumber('application')->name('applications.show');
        Route::get('tenancies', [RentalMonitoringController::class, 'tenancies'])->name('tenancies.index');
        Route::get('tenancies/{tenancy}', [RentalMonitoringController::class, 'tenancy'])->whereNumber('tenancy')->name('tenancies.show');
        Route::get('properties', [PropertyManagementController::class, 'index'])->name('properties.index');
        Route::get('properties/{property}', [PropertyManagementController::class, 'show'])->whereNumber('property')->name('properties.show');
        Route::patch('properties/{property}/{action}', [PropertyManagementController::class, 'moderate'])
            ->whereNumber('property')->whereIn('action', ['hide', 'restore'])->middleware('throttle:5,1,admin-property-moderation')->name('properties.moderate');
        Route::get('dashboard', App\Http\Controllers\Admin\DashboardController::class)->name('dashboard');
        Route::get('users', UserManagementController::class)->name('users.index');
        Route::get('users/{user}', [UserManagementController::class, 'show'])->whereNumber('user')->name('users.show');
        Route::get('users/{user}/status/{action}', [UserAccountStatusController::class, 'edit'])
            ->whereNumber('user')->whereIn('action', ['suspend', 'reactivate'])->name('users.status.edit');
        Route::patch('users/{user}/status/{action}', [UserAccountStatusController::class, 'update'])
            ->whereNumber('user')->whereIn('action', ['suspend', 'reactivate'])->middleware('throttle:5,1,admin-account-status')->name('users.status.update');
        Route::get('users/{user}/password-recovery', [UserPasswordRecoveryController::class, 'create'])->whereNumber('user')->name('users.password-recovery.create');
        Route::post('users/{user}/password-recovery', [UserPasswordRecoveryController::class, 'store'])->whereNumber('user')->middleware('throttle:5,1,admin-password-recovery')->name('users.password-recovery.store');
        Route::get('users/{user}/edit', [UserProfileController::class, 'edit'])->whereNumber('user')->name('users.edit');
        Route::patch('users/{user}', [UserProfileController::class, 'update'])->whereNumber('user')->middleware('throttle:5,1,admin-profile-edit')->name('users.update');
        Route::get('users/{user}/avatar', [UserManagementController::class, 'avatar'])->whereNumber('user')->name('users.avatar');
    });
});
