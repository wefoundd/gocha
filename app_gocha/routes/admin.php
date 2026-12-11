<?php

use App\Admin\AdminPermission as P;
use App\Http\Controllers\Admin\AccountController;
use App\Http\Controllers\Admin\AiCostController;
use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\LoginController;
use App\Http\Controllers\Admin\TwoFactorController;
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

    // AI cost page (4-01, docs/design/ai-pipeline.md): read-only, plus one audited action.
    Route::get('ai', [AiCostController::class, 'index'])->middleware('admin.can:'.P::AI_VIEW)->name('ai');
    Route::post('ai/breaker/reset', [AiCostController::class, 'resetBreaker'])->middleware('admin.can:'.P::AI_MANAGE)->name('ai.breaker.reset');

    // 3-17 adds its pages here: see "How to add a page" in docs/design/admin.md.
});
