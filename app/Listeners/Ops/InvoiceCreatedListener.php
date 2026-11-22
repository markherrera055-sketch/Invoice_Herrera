<?php

namespace App\Listeners\Ops;

use App\Libraries\MultiDB;
use App\Models\Ops\BillingJob;
use App\Services\Ops\BillingPayloads;
use App\Services\Ops\IntegrationHub;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Every invoice created in Invoice Ninja (automatic job invoices, admin app,
 * recurring) is published as invoice.created to the accounting / sales /
 * service systems. Deferred until commit so the billing job link is visible.
 */
class InvoiceCreatedListener
{
    public function handle($event): void
    {
        try {
            MultiDB::setDb($event->company->db);

            $invoice_id = $event->invoice->id;
            $company = $event->company;

            DB::afterCommit(function () use ($invoice_id, $company) {
                $invoice = \App\Models\Invoice::withTrashed()->with('client.contacts')->find($invoice_id);

                if (! $invoice || $invoice->is_deleted) {
                    return;
                }

                $jobs = BillingJob::query()->forCompany($invoice->company_id)->where('invoice_id', $invoice->id)->get();

                IntegrationHub::emit($company, 'invoice.created', [
                    'invoice' => BillingPayloads::invoice($invoice),
                    'client' => BillingPayloads::client($invoice->client),
                    'jobs' => $jobs->map(fn ($j) => BillingPayloads::job($j, false))->values()->all(),
                ], $invoice);
            });
        } catch (\Throwable $e) {
            Log::error('PCFix invoice listener failed: ' . $e->getMessage());
        }
    }
}
