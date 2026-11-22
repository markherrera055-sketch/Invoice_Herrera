<?php

namespace App\Services\Ops;

use App\Events\Invoice\InvoiceWasCreated;
use App\Factory\InvoiceFactory;
use App\Models\Invoice;
use App\Models\Quote;
use App\Models\User;
use App\Models\Ops\BillingJob;
use App\Models\Ops\JobQuote;
use App\Repositories\InvoiceRepository;
use App\Utils\Ninja;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Automatic invoice generation after service completion (TO-BE process 3).
 *
 * The invoice is produced by Invoice Ninja's own InvoiceRepository (calc engine,
 * taxes, numbering, invitations, PDF) from every customer-approved quotation of
 * the billing job (initial + approved additional repairs). Payments, status
 * updates (Unpaid / Partially Paid / Paid / Overdue), email reminders and
 * receipts then run on Invoice Ninja's native engine.
 */
class InvoiceGenerator
{
    /**
     * True when a quote belongs to a billing job. Such quotes must not be
     * auto-converted on approval (Invoice Ninja's auto_convert_quote): the invoice
     * is raised once the service is completed, covering every approved quotation.
     */
    public static function defersInvoicing(Quote $quote): bool
    {
        if (! config('pcfix.enabled') || ! $quote->id) {
            return false;
        }

        try {
            return JobQuote::query()->where('quote_id', $quote->id)->exists();
        } catch (\Illuminate\Database\QueryException $e) {
            return false; // module tables not migrated yet
        }
    }

    /** Approved quotations of the job, oldest first. */
    public function approvedQuotes(BillingJob $job)
    {
        return $job->jobQuotes()->with('quote')->get()
            ->filter(fn (JobQuote $l) => $l->decision === 'approved' && $l->quote && ! $l->quote->is_deleted
                && in_array((int) $l->quote->status_id, [Quote::STATUS_APPROVED, Quote::STATUS_CONVERTED], true))
            ->values();
    }

    /**
     * Must run inside the caller's transaction with the job row locked.
     */
    public function generate(BillingJob $job, User $by): Invoice
    {
        $lines = [];
        $sources = collect();
        $alreadyInvoiced = null;

        foreach ($this->approvedQuotes($job) as $link) {
            $quote = $link->quote;

            if ($quote->invoice_id) {
                // auto_convert_quote raised an invoice before the quote was linked to the job.
                $alreadyInvoiced ??= Invoice::withTrashed()->find($quote->invoice_id);
                continue;
            }

            foreach ((array) $quote->line_items as $item) {
                $lines[] = (array) $item;
            }

            $sources->push($quote);
        }

        if (! $lines) {
            if ($alreadyInvoiced) {
                return $alreadyInvoiced;
            }

            throw ValidationException::withMessages(['invoice' => 'Nothing to bill: the job has no customer-approved quotation.']);
        }

        $notes = implode("\n", array_filter([
            "Billing job: {$job->job_number}",
            "Service reference: {$job->external_reference}" . ($job->external_system !== 'manual' ? " ({$job->external_system} system)" : ''),
            $job->title,
            'Approved quotation(s): ' . $sources->pluck('number')->implode(', '),
            'Service completed: ' . ($job->completed_at ?? now())->format('Y-m-d'),
        ]));

        $invoice = app(InvoiceRepository::class)->save([
            'client_id' => $job->client_id,
            'line_items' => array_values($lines),
            'public_notes' => $notes,
            'po_number' => mb_substr($job->external_reference, 0, 180),
            'date' => now()->format('Y-m-d'),
        ], InvoiceFactory::create($job->company_id, $by->id));

        $invoice = $invoice->service()->fillDefaults()->save();
        $invoice = $invoice->service()->markSent()->save();

        foreach ($sources as $quote) {
            $quote->invoice_id = $invoice->id;
            $quote->status_id = Quote::STATUS_CONVERTED;
            $quote->saveQuietly();
        }

        event(new InvoiceWasCreated($invoice, $invoice->company, Ninja::eventVars($by->id)));

        return $invoice->fresh();
    }

    /** Email the invoice with Invoice Ninja's invoice mailer (never breaks billing). */
    public function email(Invoice $invoice): void
    {
        try {
            $invoice->service()->sendEmail();
        } catch (\Throwable $e) {
            Log::warning('PCFix invoice email failed: ' . $e->getMessage());
        }
    }
}
