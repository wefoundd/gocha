<?php

use App\Admin\AdminPermission as P;
use App\Http\Controllers\Admin\AccountController;
use App\Http\Controllers\Admin\AdminAccountController;
use App\Http\Controllers\Admin\AiCostController;
use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\BusinessController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\FeeController;
use App\Http\Controllers\Admin\LoginController;
use App\Http\Controllers\Admin\OrderController;
use App\Http\Controllers\Admin\PayoutController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\TwoFactorController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\VerificationController;
use Illuminate\Support\Facades\Route;

/*
| Web admin (docs/design/admin.md). Loaded with the `admin.web` middleware
| group, the `/admin` prefix and the `admin.` name prefix.
|
| No closures here: production runs `route:cache`.
*/

// Sign-in: password, then 2FA. These are the only pages without `admin.panel`.
Route::get('login', [LoginController::class, 'show'])->name('login');
Route::post('login', [LoginController::class, 'store'])->middleware('throttle:admin-login')->name('login.store');
Route::get('two-factor', [TwoFactorController::class, 'show'])->name('two-factor');
Route::post('two-factor', [TwoFactorController::class, 'verify'])->middleware('throttle:admin-2fa')->name('two-factor.verify');
Route::post('two-factor/setup', [TwoFactorController::class, 'enrol'])->middleware('throttle:admin-2fa')->name('two-factor.enrol');

// Every page below needs a signed-in admin with finished 2FA, and names the
// permission it requires (tests refuse a route here without `admin.can`).
Route::middleware('admin.panel')->group(function () {
    Route::get('/', [DashboardController::class, 'index'])->middleware('admin.can:'.P::DASHBOARD_VIEW)->name('dashboard');

    Route::post('logout', [LoginController::class, 'destroy'])->middleware('admin.can:'.P::ACCOUNT_SELF)->name('logout');

    Route::middleware('admin.can:'.P::ACCOUNT_SELF)->group(function () {
        Route::get('account', [AccountController::class, 'show'])->name('account');
        // Re-checks of the current password / code: throttled, and the session is
        // signed out after admin.reauth.max_failures wrong entries.
        Route::post('account/password', [AccountController::class, 'updatePassword'])->middleware('throttle:admin-reauth')->name('account.password');
        Route::post('account/recovery-codes', [AccountController::class, 'regenerateRecoveryCodes'])->middleware('throttle:admin-reauth')->name('account.recovery-codes');
    });

    Route::get('audit', [AuditLogController::class, 'index'])->middleware('admin.can:'.P::AUDIT_VIEW)->name('audit');

    // 3-17 pages (docs/design/admin.md section 10). Route model binding runs
    // after sign-in, 2FA and the role check (Kernel::$middlewarePriority).

    // Businesses (admin).
    Route::get('businesses', [BusinessController::class, 'index'])->middleware('admin.can:'.P::BUSINESSES_VIEW)->name('businesses');
    Route::get('businesses/{businessListing}', [BusinessController::class, 'show'])->middleware('admin.can:'.P::BUSINESSES_VIEW)->name('businesses.show');
    Route::middleware('admin.can:'.P::BUSINESSES_MANAGE)->group(function () {
        Route::post('businesses/{businessListing}/approve', [BusinessController::class, 'approve'])->name('businesses.approve');
        Route::post('businesses/{businessListing}/reject', [BusinessController::class, 'reject'])->name('businesses.reject');
        Route::post('businesses/{businessListing}/suspend', [BusinessController::class, 'suspend'])->name('businesses.suspend');
        Route::post('businesses/{businessListing}/unsuspend', [BusinessController::class, 'unsuspend'])->name('businesses.unsuspend');
    });

    // Verifications (admin). The document is served only here, to a signed-in
    // admin, through a URL signed for a few minutes.
    Route::get('verifications', [VerificationController::class, 'index'])->middleware('admin.can:'.P::VERIFICATIONS_VIEW)->name('verifications');
    Route::get('verifications/{verificationSubmission}', [VerificationController::class, 'show'])->middleware('admin.can:'.P::VERIFICATIONS_VIEW)->name('verifications.show');
    Route::get('verifications/{verificationSubmission}/document', [VerificationController::class, 'document'])
        ->middleware(['admin.can:'.P::VERIFICATIONS_VIEW, 'signed:relative'])->name('verifications.document');
    Route::middleware('admin.can:'.P::VERIFICATIONS_MANAGE)->group(function () {
        Route::post('verifications/{verificationSubmission}/approve', [VerificationController::class, 'approve'])->name('verifications.approve');
        Route::post('verifications/{verificationSubmission}/reject', [VerificationController::class, 'reject'])->name('verifications.reject');
    });

    // Reports (support and admin).
    Route::get('reports', [ReportController::class, 'index'])->middleware('admin.can:'.P::REPORTS_VIEW)->name('reports');
    Route::get('reports/{contentReport}', [ReportController::class, 'show'])->middleware('admin.can:'.P::REPORTS_VIEW)->name('reports.show');
    Route::post('reports/{contentReport}/close', [ReportController::class, 'close'])->middleware('admin.can:'.P::REPORTS_HANDLE)->name('reports.close');

    // Users (lookup: support and admin; disable / enable: admin).
    Route::get('users', [UserController::class, 'index'])->middleware('admin.can:'.P::USERS_VIEW)->name('users');
    Route::get('users/{user}', [UserController::class, 'show'])->middleware('admin.can:'.P::USERS_VIEW)->name('users.show');
    Route::middleware('admin.can:'.P::USERS_DISABLE)->group(function () {
        Route::post('users/{user}/disable', [UserController::class, 'disable'])->name('users.disable');
        Route::post('users/{user}/enable', [UserController::class, 'enable'])->name('users.enable');
    });

    // Orders and reservations (admin, read-only).
    Route::middleware('admin.can:'.P::ORDERS_VIEW)->group(function () {
        Route::get('orders', [OrderController::class, 'index'])->name('orders');
        Route::get('orders/{order}', [OrderController::class, 'show'])->name('orders.show');
        Route::get('reservations/{reservation}', [OrderController::class, 'showReservation'])->name('reservations.show');
    });

    // Fee (admin). Reads and writes the 3-14 table once it exists.
    Route::get('fees', [FeeController::class, 'index'])->middleware('admin.can:'.P::FEES_VIEW)->name('fees');
    Route::post('fees', [FeeController::class, 'update'])->middleware('admin.can:'.P::FEES_MANAGE)->name('fees.update');

    // Payouts overview (admin, read-only, 3-14 ledger tables).
    Route::get('payouts', [PayoutController::class, 'index'])->middleware('admin.can:'.P::PAYOUTS_VIEW)->name('payouts');

    // Admin sign-ins (admin): the web side of gocha:admin-create / -disable / -reset-2fa.
    Route::get('admins', [AdminAccountController::class, 'index'])->middleware('admin.can:'.P::ADMINS_VIEW)->name('admins');
    Route::middleware('admin.can:'.P::ADMINS_MANAGE)->group(function () {
        // Create and reset-2fa re-check the acting admin's password (step-up): throttled like the account page.
        Route::post('admins', [AdminAccountController::class, 'store'])->middleware('throttle:admin-reauth')->name('admins.store');
        Route::post('admins/{adminAccount}/disable', [AdminAccountController::class, 'disable'])->name('admins.disable');
        Route::post('admins/{adminAccount}/enable', [AdminAccountController::class, 'enable'])->name('admins.enable');
        Route::post('admins/{adminAccount}/reset-2fa', [AdminAccountController::class, 'resetTwoFactor'])->middleware('throttle:admin-reauth')->name('admins.reset-2fa');
    });

    // AI cost page (4-01, docs/design/ai-pipeline.md): read-only, plus one audited action behind a password re-check.
    Route::get('ai', [AiCostController::class, 'index'])->middleware('admin.can:'.P::AI_VIEW)->name('ai');
    Route::post('ai/breaker/reset', [AiCostController::class, 'resetBreaker'])->middleware(['admin.can:'.P::AI_MANAGE, 'throttle:admin-reauth'])->name('ai.breaker.reset');
});
