<?php

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Ops\Concerns\ParsesQuoteLines;
use App\Models\Client;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Ops\BillingJob;
use App\Models\Ops\JobQuote;
use App\Models\Ops\QuoteTemplate;
use App\Models\Ops\Receipt;
use App\Services\Ops\BillingJobService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Billing jobs in the console: quotation preparation (template or custom
 * lines), digital approval tracking, additional-repair quotations, completion
 * -> automatic invoice. Normally the service system drives these steps through
 * the API; the console covers walk-ins and manual follow-up.
 */
class BillingJobController extends OpsController
{
    use ParsesQuoteLines;

    public function index(Request $request)
    {
        $request->validate(['status' => ['nullable', Rule::in(array_keys(BillingJob::STATUSES))], 'q' => 'nullable|string|max:100']);

        $query = BillingJob::query()->forCompany($this->companyId())->with(['client', 'invoice']);

        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }

        if ($q = $request->input('q')) {
            $query->where(fn ($w) => $w->where('job_number', 'like', "%{$q}%")->orWhere('external_reference', 'like', "%{$q}%")->orWhere('title', 'like', "%{$q}%")
                ->orWhereHas('client', fn ($c) => $c->where('name', 'like', "%{$q}%")));
        }

        $counts = BillingJob::query()->forCompany($this->companyId())->selectRaw('status, COUNT(*) c')->groupBy('status')->pluck('c', 'status');

        return view('ops::jobs.index', [
            'jobs' => $query->orderByDesc('id')->paginate(25)->withQueryString(),
            'counts' => $counts,
            'status' => $status,
        ]);
    }

    public function create(Request $request)
    {
        $clients = Client::query()->where('company_id', $this->companyId())->where('is_deleted', false)->orderBy('name')->limit(1000)->get(['id', 'name', 'number']);

        return view('ops::jobs.create', ['clients' => $clients, 'selected' => $request->input('client')]);
    }

    public function store(Request $request, BillingJobService $service)
    {
        $data = $request->validate([
            'client' => 'required|string|max:40',
            'external_system' => ['required', Rule::in(config('pcfix.external_systems'))],
            'external_reference' => 'nullable|string|max:100',
            'title' => 'required|string|max:191',
            'description' => 'nullable|string|max:2000',
        ]);

        $client = $this->findClient($data['client']);

        [$job, $created] = $service->open($this->company(), $this->user(), $client, $data);

        return redirect()->route('ops.jobs.show', $job->hashed_id)
            ->with('ops_success', $created ? "Billing job {$job->job_number} opened." : "Reference {$job->external_reference} already has billing job {$job->job_number}.");
    }

    public function show(string $id)
    {
        $job = BillingJob::forCompanyOrFail($this->companyId(), $id);
        $job->load(['client.contacts', 'invoice', 'user']);

        $links = $job->jobQuotes()->with(['quote', 'parentQuote', 'template', 'decidedByContact', 'decidedByUser'])->get();
        $payments = $job->invoice
            ? Payment::query()->where('company_id', $this->companyId())->where('is_deleted', false)->whereHas('invoices', fn ($q) => $q->where('invoices.id', $job->invoice_id))->orderBy('date')->get()
            : collect();

        return view('ops::jobs.show', [
            'job' => $job,
            'links' => $links,
            'hasPending' => $links->contains(fn (JobQuote $l) => ! $l->decision && $l->quote && in_array((int) $l->quote->status_id, [1, 2], true)),
            'hasApproved' => $links->contains(fn (JobQuote $l) => $l->decision === 'approved'),
            'templates' => QuoteTemplate::query()->forCompany($this->companyId())->where('is_active', true)->orderBy('category')->orderBy('name')->get(),
            'products' => Product::query()->where('company_id', $this->companyId())->where('is_deleted', false)->orderBy('product_key')->limit(500)->get(),
            'payments' => $payments,
            'receipts' => Receipt::query()->forCompany($this->companyId())->whereIn('payment_id', $payments->pluck('id'))->get()->keyBy('payment_id'),
        ]);
    }

    public function quote(Request $request, string $id, BillingJobService $service)
    {
        $job = BillingJob::forCompanyOrFail($this->companyId(), $id);

        $request->validate([
            'mode' => 'required|in:template,custom',
            'kind' => 'required|in:initial,additional',
            'template' => 'nullable|required_if:mode,template|string|max:40',
            'reason' => 'nullable|required_if:kind,additional|string|max:1000',
            'send' => 'nullable|boolean',
        ]);

        $template = $request->input('mode') === 'template' ? QuoteTemplate::forCompanyOrFail($this->companyId(), $request->input('template')) : null;
        $lines = $request->input('mode') === 'custom' ? $this->parseQuoteLines($request, $this->companyId()) : [];

        $link = $service->issueQuote($job, $this->user(), $lines, $request->input('kind'), $template, $request->input('reason'), $request->boolean('send', true));

        return $this->done("Quotation {$link->quote->number} issued" . ($request->boolean('send', true) ? ' and emailed to the customer for digital approval.' : '. The customer can approve it in the client portal.'));
    }

    public function withdraw(string $id, string $link, BillingJobService $service)
    {
        $job = BillingJob::forCompanyOrFail($this->companyId(), $id);
        $jobQuote = JobQuote::forCompanyOrFail($this->companyId(), $link);
        abort_unless((int) $jobQuote->billing_job_id === (int) $job->id, 404);

        $service->withdrawQuote($jobQuote, $this->user());

        return $this->done("Quotation {$jobQuote->quote?->number} withdrawn.");
    }

    public function complete(Request $request, string $id, BillingJobService $service)
    {
        $job = BillingJob::forCompanyOrFail($this->companyId(), $id);
        $request->validate(['summary' => 'nullable|string|max:2000', 'send' => 'nullable|boolean']);

        [$invoice, $created] = $service->complete($job, $this->user(), $request->input('summary'), $request->boolean('send', true));

        return $this->done($created
            ? "Service completed. Invoice {$invoice->number} generated" . ($request->boolean('send', true) ? ' and emailed to the customer.' : '.')
            : "This job was already invoiced ({$invoice->number}).");
    }

    public function cancel(Request $request, string $id, BillingJobService $service)
    {
        $job = BillingJob::forCompanyOrFail($this->companyId(), $id);
        $data = $request->validate(['reason' => 'required|string|max:500']);

        $service->cancel($job, $this->user(), $data['reason']);

        return $this->done("Billing job {$job->job_number} cancelled.");
    }

    private function findClient(string $hashed): Client
    {
        $id = $this->decodePrimaryKey($hashed, true);
        abort_unless(is_numeric($id), 404);

        return Client::query()->where('company_id', $this->companyId())->where('is_deleted', false)->whereKey($id)->firstOrFail();
    }
}
