<?php

namespace App\Services\Ops;

use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Quote;
use App\Models\User;
use App\Models\Ops\BillingJob;
use App\Models\Ops\JobQuote;
use App\Models\Ops\OpsSequence;
use App\Models\Ops\QuoteTemplate;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Billing side of a service job (TO-BE processes 1 and 2):
 *
 *   service system opens the job ──> quotation prepared from a standard template
 *   ──> customer approves / rejects digitally in the client portal (approval record)
 *   ──> "repair may begin" event to the service system
 *   ──> additional repairs: additional quotation linked to the approved one, approved digitally
 *   ──> service system reports completion ──> invoice generated automatically.
 *
 * The service job itself (intake, technician, repair work) lives in the service
 * system; billing only keeps its external reference.
 */
class BillingJobService
{
    public function __construct(private QuoteBuilder $quotes, private InvoiceGenerator $invoices) {}

    /**
     * Open (or return) the billing job for an external service job. Idempotent on
     * (external_system, external_reference).
     *
     * @return array{0: BillingJob, 1: bool} [job, created]
     */
    public function open(Company $company, User $by, Client $client, array $data): array
    {
        $system = $data['external_system'] ?? 'service';
        $reference = trim((string) ($data['external_reference'] ?? ''));

        if ($reference === '') {
            $reference = OpsSequence::next($company->id, 'MAN');
            $system = 'manual';
        }

        return DB::transaction(function () use ($company, $by, $client, $data, $system, $reference) {
            $existing = BillingJob::withTrashed()->forCompany($company->id)
                ->where('external_system', $system)->where('external_reference', $reference)
                ->lockForUpdate()->first();

            if ($existing) {
                if ((int) $existing->client_id !== (int) $client->id) {
                    throw ValidationException::withMessages(['external_reference' => "Reference {$reference} already belongs to another customer's billing job ({$existing->job_number})."]);
                }

                return [$existing, false];
            }

            $job = new BillingJob();
            $job->company_id = $company->id;
            $job->client_id = $client->id;
            $job->user_id = $by->id;
            $job->job_number = OpsSequence::next($company->id, 'BJ');
            $job->external_system = $system;
            $job->external_reference = $reference;
            $job->title = mb_substr((string) ($data['title'] ?? 'Service job ' . $reference), 0, 191);
            $job->description = $data['description'] ?? null;
            $job->status = 'open';
            $job->save();

            AuditLogger::log($company->id, 'billing_job.opened', $job, ['external' => "{$system}:{$reference}"], $by->id);

            return [$job, true];
        });
    }

    /**
     * Issue a quotation for the job through Invoice Ninja (emailed for digital approval).
     *
     * kind = initial    : the first / replacement quotation (no approved quotation yet)
     * kind = additional : additional repairs found during service; requires an approved
     *                     quotation and a reason; linked to that quotation.
     */
    public function issueQuote(BillingJob $job, User $by, array $lines, string $kind = 'initial', ?QuoteTemplate $template = null, ?string $reason = null, bool $send = true): JobQuote
    {
        if (! $lines && $template) {
            $lines = QuoteBuilder::templateLines($template);
        }

        if (! $lines) {
            throw ValidationException::withMessages(['lines' => 'Add at least one line or choose a quotation template.']);
        }

        return DB::transaction(function () use ($job, $by, $lines, $kind, $template, $reason, $send) {
            /** @var BillingJob $locked */
            $locked = BillingJob::query()->whereKey($job->id)->lockForUpdate()->firstOrFail();

            if ($locked->isClosed()) {
                throw ValidationException::withMessages(['status' => "Billing job {$locked->job_number} is {$locked->statusLabel()}; no new quotation can be issued."]);
            }

            $links = $locked->jobQuotes()->with('quote')->get();

            if ($links->contains(fn (JobQuote $l) => $this->isPending($l))) {
                throw ValidationException::withMessages(['quote' => 'A quotation is still awaiting the customer\'s decision. Withdraw it before issuing another one.']);
            }

            $approved = $links->filter(fn (JobQuote $l) => $l->decision === 'approved');
            $parent = null;

            if ($kind === 'additional') {
                if ($approved->isEmpty()) {
                    throw ValidationException::withMessages(['kind' => 'Additional repairs need an approved quotation first. Issue an initial quotation instead.']);
                }

                if (trim((string) $reason) === '') {
                    throw ValidationException::withMessages(['reason' => 'Explain the additional repairs found (shown to the customer).']);
                }

                $parent = $approved->firstWhere('kind', 'initial') ?? $approved->first();
            } elseif ($approved->isNotEmpty()) {
                throw ValidationException::withMessages(['kind' => 'This job already has an approved quotation. Use an additional quotation for extra work.']);
            }

            $client = Client::query()->whereKey($locked->client_id)->firstOrFail();

            $notes = implode("\n", array_filter([
                $kind === 'additional'
                    ? "Additional repairs for {$locked->title} (ref {$locked->external_reference}), supplementing quotation {$parent?->quote?->number}."
                    : "Quotation for {$locked->title} (ref {$locked->external_reference}).",
                $reason ? 'Reason: ' . $reason : null,
                $template?->public_notes,
                'Work starts only after you approve this quotation online.',
            ]));

            $quote = $this->quotes->issue($client, $by->id, $lines, [
                'public_notes' => $notes,
                'terms' => $template?->terms,
                'po_number' => $locked->external_reference,
                'valid_days' => $template?->valid_days,
            ], $send);

            $link = new JobQuote();
            $link->company_id = $locked->company_id;
            $link->billing_job_id = $locked->id;
            $link->quote_id = $quote->id;
            $link->kind = $kind === 'additional' ? 'additional' : 'initial';
            $link->parent_quote_id = $parent?->quote_id;
            $link->template_id = $template?->id;
            $link->reason = $reason ?: null;
            $link->save();

            $this->refreshStatus($locked);

            AuditLogger::log($locked->company_id, 'quote.issued', $locked, ['quote' => $quote->number, 'kind' => $link->kind, 'amount' => round((float) $quote->amount, 2), 'template' => $template?->name], $by->id);

            IntegrationHub::emit($locked->company, 'quote.sent', [
                'job' => BillingPayloads::job($locked, false),
                'quote' => BillingPayloads::quote($quote, $link),
            ], $locked);

            return $link;
        });
    }

    /** Withdraw a quotation the customer has not decided on yet. */
    public function withdrawQuote(JobQuote $link, User $by): void
    {
        DB::transaction(function () use ($link, $by) {
            $link = JobQuote::query()->whereKey($link->id)->lockForUpdate()->firstOrFail();
            $quote = $link->quote;

            if (! $this->isPending($link)) {
                throw ValidationException::withMessages(['quote' => 'Only a quotation awaiting the customer\'s decision can be withdrawn.']);
            }

            $quote->status_id = Quote::STATUS_CANCELLED;
            $quote->saveQuietly();

            $link->decision = 'withdrawn';
            $link->decided_at = now();
            $link->decision_channel = 'staff';
            $link->decided_by_user_id = $by->id;
            $link->save();

            $job = $link->billingJob;
            $this->refreshStatus($job);

            AuditLogger::log($job->company_id, 'quote.withdrawn', $job, ['quote' => $quote->number], $by->id);
            IntegrationHub::emit($job->company, 'quote.withdrawn', ['job' => BillingPayloads::job($job, false), 'quote' => BillingPayloads::quote($quote, $link)], $job);
        });
    }

    /**
     * Records the customer's (or staff's) decision on a job quotation. Called from
     * Invoice Ninja's native quote approval events. Returns false for quotes that
     * do not belong to a billing job.
     */
    public function recordDecision(Quote $quote, string $decision, string $channel, ?int $contact_id = null, ?int $user_id = null, ?string $notes = null): bool
    {
        $link = JobQuote::query()->where('quote_id', $quote->id)->first();

        if (! $link) {
            return false;
        }

        DB::transaction(function () use ($link, $quote, $decision, $channel, $contact_id, $user_id, $notes) {
            $link = JobQuote::query()->whereKey($link->id)->lockForUpdate()->firstOrFail();

            if ($link->decision === $decision) {
                return; // same event delivered twice
            }

            $link->decision = $decision;
            $link->decided_at = now();
            $link->decision_channel = $channel;
            $link->decided_by_contact_id = $contact_id;
            $link->decided_by_user_id = $user_id;
            $link->decision_ip = app()->runningInConsole() ? null : request()->ip();
            $link->decision_notes = $notes ? mb_substr($notes, 0, 2000) : null;
            $link->save();

            /** @var BillingJob $job */
            $job = BillingJob::query()->whereKey($link->billing_job_id)->lockForUpdate()->firstOrFail();
            $wasClosed = $job->isClosed();
            $this->refreshStatus($job);

            AuditLogger::log($job->company_id, 'quote.' . $decision, $job, ['quote' => $quote->number, 'channel' => $channel, 'kind' => $link->kind], $user_id, $contact_id);

            $what = $link->kind === 'additional' ? 'Additional repairs quotation' : 'Quotation';
            $title = "{$what} {$quote->number} {$decision}: {$job->job_number}";
            $body = "{$job->client?->present()->name()} {$decision} {$quote->number} ({$job->title}, ref {$job->external_reference})."
                . ($decision === 'approved' && ! $wasClosed ? ' The service team may proceed with this work.' : '')
                . ($wasClosed && $decision === 'approved' ? ' NOTE: the job was already invoiced/closed; bill this work separately.' : '')
                . ($notes ? " Customer note: {$notes}" : '');

            OpsNotifier::staff($job->company, 'quotes.manage', 'quote_' . $decision, 'q' . $quote->id . ':' . $decision, $title, $body, route('ops.jobs.show', $job->hashed_id));

            IntegrationHub::emit($job->company, 'quote.' . $decision, [
                'job' => BillingPayloads::job($job, false),
                'quote' => BillingPayloads::quote($quote->fresh(), $link),
            ], $job);
        });

        return true;
    }

    /**
     * Service completion reported (by the service system or staff) -> invoice generated
     * automatically from the customer-approved quotations. Idempotent: a job that is
     * already invoiced returns its invoice.
     *
     * @return array{0: Invoice, 1: bool} [invoice, created]
     */
    public function complete(BillingJob $job, User $by, ?string $summary = null, bool $send = true): array
    {
        $result = DB::transaction(function () use ($job, $by, $summary) {
            /** @var BillingJob $locked */
            $locked = BillingJob::query()->whereKey($job->id)->lockForUpdate()->firstOrFail();

            if ($locked->invoice_id && ($existing = Invoice::withTrashed()->find($locked->invoice_id))) {
                return [$locked, $existing, false];
            }

            if ($locked->status === 'cancelled') {
                throw ValidationException::withMessages(['status' => "Billing job {$locked->job_number} was cancelled."]);
            }

            $links = $locked->jobQuotes()->with('quote')->get();

            if ($links->contains(fn (JobQuote $l) => $this->isPending($l))) {
                throw ValidationException::withMessages(['quote' => 'A quotation is still awaiting the customer\'s decision. Get it approved or withdraw it before completing the job.']);
            }

            $locked->completed_at ??= now();
            $locked->completion_summary = $summary ?: $locked->completion_summary;

            $invoice = $this->invoices->generate($locked, $by);

            $locked->invoice_id = $invoice->id;
            $locked->invoiced_at = now();
            $locked->save();
            $this->refreshStatus($locked);

            AuditLogger::log($locked->company_id, 'billing_job.invoiced', $locked, ['invoice' => $invoice->number, 'amount' => round((float) $invoice->amount, 2)], $by->id);

            OpsNotifier::staff($locked->company, 'billing.view', 'job_invoiced', 'j' . $locked->id . ':invoiced', "Invoice {$invoice->number} generated: {$locked->job_number}",
                "Service completed for {$locked->client?->present()->name()} ({$locked->title}). Invoice {$invoice->number} for " . number_format((float) $invoice->amount, 2) . ' was generated automatically.',
                route('ops.jobs.show', $locked->hashed_id), email: false);

            return [$locked, $invoice, true];
        });

        [$locked, $invoice, $created] = $result;
        $job->setRawAttributes($locked->getAttributes(), true);

        if ($created && $send) {
            $this->invoices->email($invoice);
        }

        return [$invoice->fresh(), $created];
    }

    public function cancel(BillingJob $job, User $by, string $reason): void
    {
        DB::transaction(function () use ($job, $by, $reason) {
            $locked = BillingJob::query()->whereKey($job->id)->lockForUpdate()->firstOrFail();

            if ($locked->invoice_id) {
                throw ValidationException::withMessages(['status' => 'An invoiced job cannot be cancelled. Cancel or credit the invoice in Invoice Ninja instead.']);
            }

            foreach ($locked->jobQuotes()->with('quote')->get() as $link) {
                if ($this->isPending($link)) {
                    $link->quote->status_id = Quote::STATUS_CANCELLED;
                    $link->quote->saveQuietly();
                    $link->decision = 'withdrawn';
                    $link->decided_at = now();
                    $link->decision_channel = 'staff';
                    $link->decided_by_user_id = $by->id;
                    $link->save();
                }
            }

            $locked->cancelled_at = now();
            $locked->completion_summary = 'Cancelled: ' . $reason;
            $locked->save();
            $this->refreshStatus($locked);

            AuditLogger::log($locked->company_id, 'billing_job.cancelled', $locked, ['reason' => $reason], $by->id);
            IntegrationHub::emit($locked->company, 'job.cancelled', ['job' => BillingPayloads::job($locked, false), 'reason' => $reason], $locked);
            $job->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /** Payment applied to an invoice -> update the jobs billed by it. */
    public function onInvoicePayment(Invoice $invoice): void
    {
        BillingJob::query()->forCompany($invoice->company_id)->where('invoice_id', $invoice->id)->get()
            ->each(fn (BillingJob $job) => $this->refreshStatus($job));
    }

    /** Derive the job status from its quotations and invoice. */
    public function refreshStatus(BillingJob $job): BillingJob
    {
        $status = 'open';

        if ($job->cancelled_at) {
            $status = 'cancelled';
        } elseif ($job->invoice_id) {
            $invoice = Invoice::withTrashed()->find($job->invoice_id);
            $status = $invoice && (int) $invoice->status_id === Invoice::STATUS_PAID ? 'paid' : 'invoiced';

            if ($status === 'paid' && ! $job->paid_at) {
                $job->paid_at = now();
            }
        } else {
            $links = $job->jobQuotes()->with('quote')->get();

            if ($links->contains(fn (JobQuote $l) => $this->isPending($l))) {
                $status = 'awaiting_approval';
            } elseif ($links->contains(fn (JobQuote $l) => $l->decision === 'approved')) {
                $status = 'approved';
            } elseif ($links->contains(fn (JobQuote $l) => $l->decision === 'rejected')) {
                $status = 'declined';
            }
        }

        if ($job->status !== $status || $job->isDirty()) {
            $job->status = $status;
            $job->save();
        }

        return $job;
    }

    private function isPending(JobQuote $link): bool
    {
        return ! $link->decision && $link->quote && ! $link->quote->is_deleted
            && in_array((int) $link->quote->status_id, [Quote::STATUS_DRAFT, Quote::STATUS_SENT], true);
    }
}
