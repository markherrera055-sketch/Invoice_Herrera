<?php

/*
|--------------------------------------------------------------------------
| PCFix billing: official receipts inside the Invoice Ninja client portal
|--------------------------------------------------------------------------
| Same guard and middleware as routes/client.php (auth:contact). All lookups
| are scoped to the logged-in contact's client in the controller.
*/

use App\Http\Controllers\ClientPortal\OpsPortalController;
use Illuminate\Support\Facades\Route;

Route::group(['middleware' => ['auth:contact', 'locale', 'domain_db', 'check_client_existence'], 'prefix' => 'client', 'as' => 'client.ops.'], function () {
    Route::get('receipts', [OpsPortalController::class, 'receipts'])->name('receipts.index');
    Route::get('receipts/{id}', [OpsPortalController::class, 'showReceipt'])->name('receipts.show');
});
