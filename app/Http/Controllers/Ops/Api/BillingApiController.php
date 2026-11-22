<?php

namespace App\Http\Controllers\Ops\Api;

use App\Http\Controllers\Ops\OpsController;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Ops\BillingJob;
use App\Models\Ops\QuoteTemplate;
use App\Models\Ops\Receipt;
use App\Services\Ops\BillingJobService;
use App\Services\Ops\BillingMetrics;
use App\Services\Ops\BillingPayloads;
use App\Services\Ops\CustomerMatcher;
use App\Services\Ops\PaymentRecorder;
use App\Services\Ops\QuoteBuilder;
use App\Services\Ops\ReminderService;
use App\Utils\Traits\MakesHash;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Billing API used by the other PCFix systems (service/repair, ordering,
 * accounting, sales). Authentication: Invoice Ninja company token in the
 * X-API-TOKEN header; one token per system, owned by a user whose billing role
 * grants the needed abilities. Ids are Invoice Ninja hashed ids.
 */
class BillingApiController extends OpsController
{
    use MakesHash;

    /* ---------------- Customers ---------------- */

    /** POST /customers/resolve - validated find-or-create with duplicate detection. */
    public function resolveCustomer(Request $request, CustomerMatcher $matcher)
    {
        $data = $request->validate(CustomerMatcher::rules() + ['force_create' => 'nullable|boolean']);

        $result = $matcher->resolve($this->company(), $this->user()->id, $data, $request->boolean('force_create'));

        $candidates = collect($result['candidates'])->map(fn ($c) => [
            'client_id' => BillingPayloads::id($c['client_id']),
            'name' => $c['name'],
            'email' => $c['email'],
            'phone' => $c['phone'],
            'match' => $c['strength'],
            'reasons' => $c['reasons'],
        ])->values()->all();

        return response()->json([
            'status' => $result['status'],
            'client' => BillingPayloads::client($result['client']),
            'candidates' => $candidates,
            'message' => match ($result['status']) {
                'matched' => 'Existing customer found; no duplicate created.',
                'review' => 'Possible existing customers found. Use one of the candidate client_ids, or resend with force_create=true.',
                default => 'Customer created.',
            },
        ], match ($result['status']) {
            'created' => 201,
            'review' => 409,
            default => 200,
        });
    }

    /** GET /customers/{id}/account - balances, aging, open invoices, recent payments. */
    public function customerAccount(string $id)
    {
        $client = $this->findClient($id);
        $cid = $this->companyId();

        return response()->json(['data' => [
            'client' => BillingPayloads::client($client),
            'aging' => BillingMetrics::forRange($this->company())->aging($client->id),
            'open_invoices' => Invoice::query()->where('company_id', $cid)->where('client_id', $client->id)->where('is_deleted', false)
                ->whereIn('status_id', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL])->orderBy('due_date')->get()
                ->map(fn ($i) => BillingPayloads::invoice($i, false))->values(),
            'recent_payments' => Payment::query()->where('company_id', $cid)->where('client_id', $client->id)->where('is_deleted', false)
                ->with('invoices')->orderByDesc('date')->orderByDesc('id')->limit(10)->get()
                ->map(fn ($p) => BillingPayloads::payment($p))->values(),
        ]]);
    }

    /* ---------------- Quotation templates ---------------- */

    public function templates()
    {
        return response()->json(['data' => QuoteTemplate::query()->forCompany($this->companyId())->where('is_active', true)->orderBy('name')->get()
            ->map(fn (QuoteTemplate $t) => [
                'id' => $t->hashed_id,
                'name' => $t->name,
                'category' => $t->category,
                'description' => $t->description,
                'valid_days' => $t->valid_days,
                'total' => $t->total(),
                'line_items' => BillingPayloads::lines($t->lines),
            ])->values()]);
    }

    /* ---------------- Billing jobs ---------------- */

    /** GET /jobs?external_system=&external_reference=&status= */
    public function jobs(Request $request)
    {
        $request->validate([
            'external_system' => 'nullable|string|max:40',
            'external_reference' => 'nullable|string|max:100',
            'status' => ['nullable', Rule::in(array_keys(BillingJob::STATUSES))],
        ]);

        $query = BillingJob::query()->forCompany($this->companyId())->with('invoice');

        foreach (['external_system', 'external_reference', 'status'] as $f) {
            if ($v = $request->input($f)) {
                $query->where($f, $v);
            }
        }

        $jobs = $query->orderByDesc('id')->paginate(50);

        return response()->json([
            'data' => collect($jobs->items())->map(fn ($j) => BillingPayloads::job($j, false))->values(),
            'meta' => ['total' => $jobs->total(), 'page' => $jobs->currentPage(), 'last_page' => $jobs->lastPage()],
        ]);
    }

    /** POST /jobs - open (or fetch) the billing job for a service job. Idempotent. */
    public function openJob(Request $request, BillingJobService $service)
    {
        $data = $request->validate([
            'client_id' => 'required|string|max:40',
            'external_system' => ['required', Rule::in(config('pcfix.external_systems'))],
            'external_reference' => 'required|string|max:100',
            'title' => 'required|string|max:191',
            'description' => 'nullable|string|max:2000',
        ]);

        [$job, $created] = $service->open($this->company(), $this->user(), $this->findClient($data['client_id']), $data);

        return response()->json(['data' => BillingPayloads::job($job->fresh())], $created ? 201 : 200);
    }

    public function job(string $id)
    {
        return response()->json(['data' => BillingPayloads::job(BillingJob::forCompanyOrFail($this->companyId(), $id))]);
    }

    /** POST /jobs/{id}/quotes - issue a quotation (template and/or lines) for digital approval. */
    public function issueQuote(Request $request, string $id, BillingJobService $service)
    {
        $job = BillingJob::forCompanyOrFail($this->companyId(), $id);

        $request->validate([
            'kind' => 'nullable|in:initial,additional',
            'template_id' => 'nullable|required_without:line_items|string|max:40',
            'line_items' => 'nullable|required_without:template_id|array|min:1|max:40',
            'line_items.*.product_key' => 'nullable|string|max:100',
            'line_items.*.description' => 'required_with:line_items|string|max:255',
            'line_items.*.quantity' => 'required_with:line_items|numeric|min:0.01|max:10000',
            'line_items.*.unit_price' => 'required_with:line_items|numeric|min:0|max:10000000',
            'line_items.*.type' => 'nullable|in:product,service',
            'reason' => 'nullable|required_if:kind,additional|string|max:1000',
            'send_email' => 'nullable|boolean',
        ]);

        $template = $request->filled('template_id') ? QuoteTemplate::forCompanyOrFail($this->companyId(), $request->input('template_id')) : null;
        $lines = $request->filled('line_items') ? QuoteBuilder::fromInput($request->input('line_items')) : [];

        $link = $service->issueQuote($job, $this->user(), $lines, $request->input('kind', 'initial'), $template, $request->input('reason'), $request->boolean('send_email', true));

        return response()->json(['data' => BillingPayloads::quote($link->quote->fresh(), $link), 'job' => BillingPayloads::job($job->fresh(), false)], 201);
    }

    /** POST /jobs/{id}/complete - service completed -> invoice generated automatically. */
    public function complete(Request $request, string $id, BillingJobService $service)
    {
        $job = BillingJob::forCompanyOrFail($this->companyId(), $id);
        $request->validate(['summary' => 'nullable|string|max:2000', 'send_email' => 'nullable|boolean']);

        [$invoice, $created] = $service->complete($job, $this->user(), $request->input('summary'), $request->boolean('send_email', true));

        return response()->json(['data' => BillingPayloads::invoice($invoice), 'job' => BillingPayloads::job($job->fresh(), false), 'created' => $created], $created ? 201 : 200);
    }

    public function cancel(Request $request, string $id, BillingJobService $service)
    {
        $job = BillingJob::forCompanyOrFail($this->companyId(), $id);
        $data = $request->validate(['reason' => 'required|string|max:500']);

        $service->cancel($job, $this->user(), $data['reason']);

        return response()->json(['data' => BillingPayloads::job($job->fresh(), false)]);
    }

    /* ---------------- Invoices & payments ---------------- */

    public function invoice(string $id)
    {
        return response()->json(['data' => BillingPayloads::invoice($this->findInvoice($id))]);
    }

    /** POST /payments - record a payment (idempotent on transaction_reference); receipt issued automatically. */
    public function recordPayment(Request $request, PaymentRecorder $recorder)
    {
        $data = $request->validate([
            'invoice_id' => 'required|string|max:40',
            'amount' => 'required|numeric|min:0.01|max:100000000',
            'method' => ['required', Rule::in(array_keys(config('pcfix.payment_methods')))],
            'transaction_reference' => 'nullable|string|max:100',
            'date' => 'nullable|date|before_or_equal:today',
            'notes' => 'nullable|string|max:255',
            'email_receipt' => 'nullable|boolean',
        ]);

        if ($request->has('email_receipt')) {
            $data['email_receipt'] = $request->boolean('email_receipt');
        }

        [$payment, $created] = $recorder->record($this->findInvoice($data['invoice_id']), $this->user(), $data);

        return response()->json(['data' => BillingPayloads::payment($payment->fresh(['invoices'])), 'duplicate' => ! $created], $created ? 201 : 200);
    }

    /** POST /invoices/{id}/remind - send a payment reminder now on the given channels. */
    public function remind(Request $request, string $id, ReminderService $reminders)
    {
        $invoice = $this->findInvoice($id);
        $data = $request->validate(['channels' => 'nullable|array', 'channels.*' => Rule::in(ReminderService::CHANNELS)]);

        abort_unless(in_array((int) $invoice->status_id, [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL], true), 422, 'Only open invoices can be reminded.');

        return response()->json(['data' => $reminders->sendNow($invoice, $data['channels'] ?? ReminderService::CHANNELS, $this->user())]);
    }

    public function receipts(Request $request)
    {
        $request->validate(['client_id' => 'nullable|string|max:40', 'payment_id' => 'nullable|string|max:40']);

        $query = Receipt::query()->forCompany($this->companyId());

        if ($request->filled('client_id')) {
            $query->where('client_id', $this->findClient($request->input('client_id'))->id);
        }

        if ($request->filled('payment_id')) {
            $pid = $this->decodePrimaryKey($request->input('payment_id'), true);
            $query->where('payment_id', is_numeric($pid) ? (int) $pid : 0);
        }

        return response()->json(['data' => $query->orderByDesc('id')->limit(100)->get()->map(fn ($r) => BillingPayloads::receipt($r))->values()]);
    }

    /** GET /receivables - totals, aging and top balances for monitoring. */
    public function receivables(Request $request)
    {
        $request->validate(['from' => 'nullable|date', 'to' => 'nullable|date']);
        $metrics = BillingMetrics::forRange($this->company(), $request->input('from'), $request->input('to'));

        return response()->json(['data' => [
            'currency' => $metrics->currencyCode(),
            'period' => ['from' => $metrics->from()->toDateString(), 'to' => $metrics->to()->toDateString()],
            'kpis' => $metrics->kpis(),
            'aging' => $metrics->aging(),
            'top_balances' => collect($metrics->topBalances())->map(fn ($c) => ['client_id' => BillingPayloads::id($c['id'])] + $c)->map(fn ($c) => collect($c)->except('id')->all())->values(),
        ]]);
    }

    /* ---------------- helpers ---------------- */

    private function findClient(string $hashed): Client
    {
        $id = $this->decodePrimaryKey($hashed, true);
        $client = is_numeric($id) ? Client::query()->where('company_id', $this->companyId())->where('is_deleted', false)->whereKey($id)->with('contacts')->first() : null;
        abort_unless($client, 404, 'Client not found.');

        return $client;
    }

    private function findInvoice(string $hashed): Invoice
    {
        $id = $this->decodePrimaryKey($hashed, true);
        $invoice = is_numeric($id) ? Invoice::query()->where('company_id', $this->companyId())->where('is_deleted', false)->whereKey($id)->first() : null;
        abort_unless($invoice, 404, 'Invoice not found.');

        return $invoice;
    }
}
