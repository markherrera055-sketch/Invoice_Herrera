<?php

/*
|--------------------------------------------------------------------------
| PCFix Billing REST API (JSON) for the other PCFix systems
|--------------------------------------------------------------------------
| Uses Invoice Ninja's existing API authentication (X-API-TOKEN via
| token_auth). Abilities are enforced with the same `ops.*` Gates as the
| console, and every lookup is company-scoped.
*/

use App\Http\Controllers\Ops\Api\BillingApiController;
use Illuminate\Support\Facades\Route;

Route::group(['middleware' => ['throttle:api', 'token_auth', 'valid_json', 'locale'], 'prefix' => 'api/v1/pcfix', 'as' => 'api.pcfix.'], function () {
    Route::post('customers/resolve', [BillingApiController::class, 'resolveCustomer'])->name('customers.resolve')->middleware('can:ops.customers.manage');
    Route::get('customers/{id}/account', [BillingApiController::class, 'customerAccount'])->name('customers.account')->middleware('can:ops.customers.view');

    Route::get('quote-templates', [BillingApiController::class, 'templates'])->name('templates.index')->middleware('can:ops.quotes.manage');

    Route::get('jobs', [BillingApiController::class, 'jobs'])->name('jobs.index')->middleware('can:ops.billing.view');
    Route::post('jobs', [BillingApiController::class, 'openJob'])->name('jobs.store')->middleware('can:ops.quotes.manage');
    Route::get('jobs/{id}', [BillingApiController::class, 'job'])->name('jobs.show')->middleware('can:ops.billing.view');
    Route::post('jobs/{id}/quotes', [BillingApiController::class, 'issueQuote'])->name('jobs.quotes.store')->middleware('can:ops.quotes.manage');
    Route::post('jobs/{id}/complete', [BillingApiController::class, 'complete'])->name('jobs.complete')->middleware('can:ops.invoices.generate');
    Route::post('jobs/{id}/cancel', [BillingApiController::class, 'cancel'])->name('jobs.cancel')->middleware('can:ops.quotes.manage');

    Route::get('invoices/{id}', [BillingApiController::class, 'invoice'])->name('invoices.show')->middleware('can:ops.billing.view');
    Route::post('invoices/{id}/remind', [BillingApiController::class, 'remind'])->name('invoices.remind')->middleware('can:ops.reminders.send');
    Route::post('payments', [BillingApiController::class, 'recordPayment'])->name('payments.store')->middleware('can:ops.payments.record');
    Route::get('receipts', [BillingApiController::class, 'receipts'])->name('receipts.index')->middleware('can:ops.billing.view');
    Route::get('receivables', [BillingApiController::class, 'receivables'])->name('receivables')->middleware('can:ops.billing.view');
});
