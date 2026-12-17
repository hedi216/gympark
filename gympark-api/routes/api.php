<?php

use App\Http\Controllers\AccountsController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\CoursesController;
use App\Http\Controllers\MemberController;
use App\Http\Controllers\OperationsController;
use App\Http\Controllers\PricingController;
use App\Http\Controllers\PublicController;
use App\Http\Controllers\SpinningController;
use Illuminate\Support\Facades\Route;

// All paths are prefixed with /api. Identifiers must be UUIDs (otherwise 404, as {id:guid}).
foreach (['id', 'memberId', 'sessionId'] as $parameter) {
    Route::pattern($parameter, \App\Support\Guid::PATTERN);
}

// ASP.NET routes were case-insensitive; keep both spellings of the [controller] routes.
foreach (['health', 'Health'] as $path) {
    Route::get($path, [PublicController::class, 'health']);
}
foreach (['membershipplans', 'MembershipPlans'] as $path) {
    Route::get($path, [PublicController::class, 'plans']);
    Route::get("$path/{id}", [PublicController::class, 'showPlan']);
}
Route::get('gymprofile', [PublicController::class, 'gymProfile']);
Route::get('public/pricing', [PricingController::class, 'public']);
Route::get('public/service-status', [BillingController::class, 'status']);

Route::prefix('auth')->controller(AuthController::class)->group(function () {
    Route::post('login', 'login')->middleware('gym.throttle');
    Route::get('me', 'me')->middleware('gym:auth');
    Route::post('change-password', 'changePassword')->middleware(['gym:auth', 'gym.throttle']);
    Route::post('logout', 'logout')->middleware('gym:auth');
});

foreach (['members' => ['MEMBER', 'staff'], 'employees' => ['EMPLOYEE', 'admin']] as $prefix => [$role, $policy]) {
    Route::prefix($prefix)->middleware("gym:$policy")->controller(AccountsController::class)->group(function () use ($role) {
        foreach ([
            Route::get('/', 'index'), Route::get('suggest-username', 'suggest'), Route::get('{id}', 'show'), Route::post('/', 'store'),
            Route::put('{id}', 'update'), Route::post('{id}/send-credentials', 'sendCredentials'), Route::post('{id}/change-password', 'changePassword'),
            Route::post('{id}/deactivate', 'deactivate'), Route::post('{id}/reactivate', 'reactivate'),
        ] as $route) {
            $route->defaults('role', $role);
        }
    });
}

Route::controller(CoursesController::class)->group(function () {
    Route::get('courses', 'index');
    Route::middleware('gym:staff')->group(function () {
        Route::get('courses/manage', 'manage');
        Route::post('courses', 'store');
        Route::put('courses/{id}', 'update');
        Route::get('class-series', 'series');
        Route::post('class-series', 'storeSeries');
        Route::put('class-series/{id}', 'updateSeries');
        Route::post('class-series/generate', 'generate');
        Route::get('class-sessions/manage', 'manageSessions');
        Route::put('class-sessions/{id}', 'updateSession');
        Route::post('class-sessions/{id}/cancel', 'cancelSession');
        Route::get('class-sessions/{id}/reservations', 'participants');
        Route::post('class-sessions/{id}/reservations', 'book');
        Route::delete('class-sessions/{id}/reservations/{memberId}', 'cancelBooking');
    });
    Route::get('class-sessions', 'sessions');
    Route::get('class-sessions/{id}', 'session');
    Route::prefix('me/class-reservations')->middleware('gym:member')->group(function () {
        Route::get('/', 'myReservations');
        Route::post('{sessionId}', 'myBook');
        Route::delete('{sessionId}', 'myCancel');
    });
});

Route::prefix('me')->middleware('gym:member')->controller(MemberController::class)->group(function () {
    Route::get('/', 'show');
    Route::put('profile', 'profile');
});

Route::prefix('operations')->middleware('gym:staff')->controller(OperationsController::class)->group(function () {
    Route::get('members/{memberId}', 'member');
    Route::post('members/{memberId}/subscriptions', 'subscribe');
    Route::post('subscriptions/{id}/cancel', 'cancelSubscription');
    Route::get('subscriptions', 'subscriptions');
    Route::get('attendance', 'attendance');
    Route::post('attendance', 'checkIn');
    Route::get('payments', 'payments');
    Route::post('payments', 'payment');
    Route::get('overview', 'overview');
});

Route::prefix('settings/pricing')->middleware('gym:admin')->controller(PricingController::class)->group(function () {
    Route::get('/', 'show');
    Route::put('/', 'update');
    Route::post('preview', 'preview');
});

Route::prefix('spinning')->middleware('gym:auth')->controller(SpinningController::class)->group(function () {
    Route::get('sessions', 'sessions');
    Route::get('sessions/{id}', 'session');
    Route::middleware('gym:member')->group(function () {
        Route::get('me', 'dashboard');
        Route::get('reservations', 'reservations');
        Route::post('sessions/{id}/reservations', 'book');
        Route::delete('reservations/{id}', 'cancel');
    });
    Route::middleware('gym:staff')->group(function () {
        Route::get('layouts', 'layouts');
        Route::post('layouts', 'createLayout');
        Route::post('sessions', 'createSession');
        Route::get('sessions/{id}/reservations', 'participants');
        Route::post('reservations/{id}/attendance', 'attendance');
        Route::post('members/{id}/reset-sanction', 'resetSanction');
        Route::get('members/{id}/audit', 'memberAudit');
        Route::get('overview', 'overview');
        Route::get('members/{id}', 'memberDetails');
        Route::get('manage/sessions', 'manageSessions');
        Route::post('schedule/preview', 'previewSchedule');
        Route::post('schedule', 'schedule');
        Route::put('sessions/{id}', 'updateSession');
        Route::post('sessions/{id}/cancel', 'cancelSession');
        Route::post('sessions/{id}/staff-reservations', 'staffBook');
        Route::post('sessions/{id}/attendance', 'attendanceBatch');
    });
    Route::middleware('gym:admin')->group(function () {
        Route::get('policy', 'policy');
        Route::put('policy', 'setPolicy');
        Route::get('audit', 'globalAudit');
    });
});

// Provider module: Super Admin only. The banners are the single exception: the Gym Park administrator reads them.
Route::get('billing/payments', [BillingController::class, 'payments'])->middleware('gym:admin');
Route::get('billing/banners', [BillingController::class, 'banners'])->middleware('gym:owner');
Route::prefix('billing')->middleware('gym:super')->controller(BillingController::class)->group(function () {
    Route::get('dashboard', 'dashboard');
    Route::get('dues', 'dues');
    Route::post('dues', 'storeDue');
    Route::get('dues/{id}', 'due');
    Route::put('dues/{id}', 'updateDue');
    Route::post('dues/{id}/archive', 'archiveDue');
    Route::post('dues/{id}/pay', 'payDue');
    Route::post('dues/{id}/unpay', 'unpayDue');
    Route::get('services', 'services');
    Route::post('services/{service}/suspend', 'suspendService');
    Route::post('services/{service}/resume', 'resumeService');
    Route::get('recipients', 'recipients');
    Route::post('recipients', 'addRecipient');
    Route::put('recipients/{id}', 'updateRecipient');
    Route::delete('recipients/{id}', 'deleteRecipient');
    Route::get('notifications', 'notifications');
    Route::get('audit', 'audit');
});
