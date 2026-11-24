<?php

/*
|--------------------------------------------------------------------------
| PCFix Billing Console (staff)
|--------------------------------------------------------------------------
| Loaded by App\Providers\PCFixServiceProvider inside the "web" middleware
| group (sessions + CSRF). Every staff route requires `ops_auth` and an
| explicit `can:ops.*` ability.
*/

use App\Http\Controllers\Ops\AdminController;
use App\Http\Controllers\Ops\AkauntingController;
use App\Http\Controllers\Ops\AuthController;
use App\Http\Controllers\Ops\BillingController;
use App\Http\Controllers\Ops\BillingJobController;
use App\Http\Controllers\Ops\CustomerController;
use App\Http\Controllers\Ops\DashboardController;
use App\Http\Controllers\Ops\IntegrationController;
use App\Http\Controllers\Ops\QuoteTemplateController;
use App\Http\Controllers\Ops\ReceiptController;
use Illuminate\Support\Facades\Route;

Route::prefix('ops')->name('ops.')->group(function () {
    Route::get('login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('login', [AuthController::class, 'login'])->name('login.submit')->middleware('throttle:8,1');
    Route::post('logout', [AuthController::class, 'logout'])->name('logout');

    Route::middleware('ops_auth')->group(function () {
        Route::get('/', [DashboardController::class, 'index'])->name('dashboard')->middleware('can:ops.dashboard.view');
        Route::post('company/switch', [AuthController::class, 'switchCompany'])->name('company.switch');
        Route::get('notifications', [DashboardController::class, 'notifications'])->name('notifications');
        Route::post('notifications/read', [DashboardController::class, 'markRead'])->name('notifications.read');

        /* Customers (billing accounts) */
        Route::get('customers', [CustomerController::class, 'index'])->name('customers.index')->middleware('can:ops.customers.view');
        Route::get('customers/new', [CustomerController::class, 'create'])->name('customers.create')->middleware('can:ops.customers.manage');
        Route::post('customers', [CustomerController::class, 'store'])->name('customers.store')->middleware('can:ops.customers.manage');
        Route::get('customers/{client}', [CustomerController::class, 'show'])->name('customers.show')->middleware('can:ops.customers.view');

        /* Billing jobs: quotations, approval, completion -> invoice */
        Route::get('jobs', [BillingJobController::class, 'index'])->name('jobs.index')->middleware('can:ops.billing.view');
        Route::get('jobs/new', [BillingJobController::class, 'create'])->name('jobs.create')->middleware('can:ops.quotes.manage');
        Route::post('jobs', [BillingJobController::class, 'store'])->name('jobs.store')->middleware('can:ops.quotes.manage');
        Route::get('jobs/{id}', [BillingJobController::class, 'show'])->name('jobs.show')->middleware('can:ops.billing.view');
        Route::post('jobs/{id}/quotes', [BillingJobController::class, 'quote'])->name('jobs.quote')->middleware('can:ops.quotes.manage');
        Route::post('jobs/{id}/quotes/{link}/withdraw', [BillingJobController::class, 'withdraw'])->name('jobs.withdraw')->middleware('can:ops.quotes.manage');
        Route::post('jobs/{id}/complete', [BillingJobController::class, 'complete'])->name('jobs.complete')->middleware('can:ops.invoices.generate');
        Route::post('jobs/{id}/cancel', [BillingJobController::class, 'cancel'])->name('jobs.cancel')->middleware('can:ops.quotes.manage');

        /* Standardized quotation templates */
        Route::middleware('can:ops.templates.manage')->group(function () {
            Route::get('quote-templates', [QuoteTemplateController::class, 'index'])->name('templates.index');
            Route::get('quote-templates/new', [QuoteTemplateController::class, 'create'])->name('templates.create');
            Route::post('quote-templates', [QuoteTemplateController::class, 'store'])->name('templates.store');
            Route::get('quote-templates/{id}/edit', [QuoteTemplateController::class, 'edit'])->name('templates.edit');
            Route::put('quote-templates/{id}', [QuoteTemplateController::class, 'update'])->name('templates.update');
        });

        /* Payments, receivables, reminders */
        Route::get('billing', [BillingController::class, 'index'])->name('billing.index')->middleware('can:ops.billing.view');
        Route::post('billing/invoices/{invoice}/payments', [BillingController::class, 'recordPayment'])->name('billing.payment')->middleware('can:ops.payments.record');
        Route::post('billing/invoices/{invoice}/remind', [BillingController::class, 'remind'])->name('billing.remind')->middleware('can:ops.reminders.send');

        /* Official receipts */
        Route::get('receipts', [ReceiptController::class, 'index'])->name('receipts.index')->middleware('can:ops.billing.view');
        Route::get('receipts/{id}', [ReceiptController::class, 'show'])->name('receipts.show')->middleware('can:ops.billing.view');
        Route::post('receipts/{id}/email', [ReceiptController::class, 'email'])->name('receipts.email')->middleware('can:ops.payments.record');

        /* Integration with the other PCFix systems */
        Route::get('integrations', [IntegrationController::class, 'index'])->name('integrations.index')->middleware('can:ops.integrations.view');
        Route::get('integrations/akaunting', [AkauntingController::class, 'index'])->name('akaunting.index')->middleware('can:ops.integrations.view');
        Route::post('integrations/akaunting/check', [AkauntingController::class, 'check'])->name('akaunting.check')->middleware('can:ops.integrations.manage');
        Route::post('integrations/akaunting/{id}/retry', [AkauntingController::class, 'retry'])->name('akaunting.retry')->middleware('can:ops.integrations.manage');
        Route::post('integrations/akaunting/{id}/reviewed', [AkauntingController::class, 'reviewed'])->name('akaunting.reviewed')->middleware('can:ops.integrations.manage');
        Route::get('integrations/api', [IntegrationController::class, 'api'])->name('integrations.api')->middleware('can:ops.integrations.view');
        Route::get('integrations/{id}', [IntegrationController::class, 'show'])->name('integrations.show')->middleware('can:ops.integrations.view');
        Route::post('integrations/{id}/retry', [IntegrationController::class, 'retry'])->name('integrations.retry')->middleware('can:ops.integrations.manage');

        /* Administration */
        Route::middleware('can:ops.admin.users')->group(function () {
            Route::get('admin/users', [AdminController::class, 'users'])->name('admin.users');
            Route::put('admin/users/{user}', [AdminController::class, 'updateUser'])->name('admin.users.update');
            Route::get('admin/settings', [AdminController::class, 'settings'])->name('admin.settings');
        });
        Route::get('admin/audit', [AdminController::class, 'audit'])->name('admin.audit')->middleware('can:ops.audit.view');
    });
});
