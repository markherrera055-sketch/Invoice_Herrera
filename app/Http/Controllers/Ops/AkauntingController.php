<?php

namespace App\Http\Controllers\Ops;

use App\Models\Client;
use App\Models\Credit;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Ops\AkauntingLink;
use App\Services\Ops\Akaunting\AkauntingClient;
use App\Services\Ops\Akaunting\AkauntingException;
use App\Services\Ops\Akaunting\AkauntingSync;
use App\Services\Ops\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Akaunting sync monitor (billing console > Integration > Akaunting Sync):
 * connection status, last successful sync, per-entity status, failures,
 * records needing manual review, reconciliation details, retry and
 * "mark reviewed". Credentials are never shown.
 */
class AkauntingController extends OpsController
{
    private const STATUSES = ['pending', 'synced', 'mismatch', 'needs_review', 'failed', 'skipped', 'reviewed'];

    private const ENTITIES = ['contact' => 'Customers', 'invoice' => 'Invoices', 'transaction' => 'Payments', 'credit' => 'Credit notes'];

    public function index(Request $request)
    {
        $request->validate([
            'status' => 'nullable|in:attention,' . implode(',', self::STATUSES),
            'entity' => 'nullable|in:' . implode(',', array_keys(self::ENTITIES)),
        ]);

        $base = fn () => AkauntingLink::query()->forCompany($this->companyId());
        $query = $base();

        if ($s = $request->input('status')) {
            $s === 'attention' ? $query->whereIn('status', ['failed', 'mismatch', 'needs_review']) : $query->where('status', $s);
        }

        if ($e = $request->input('entity')) {
            $query->where('entity', $e);
        }

        $links = $query->orderByDesc('updated_at')->orderByDesc('id')->paginate(40)->withQueryString();

        $byEntity = $base()->selectRaw('entity, status, COUNT(*) c')->groupBy('entity', 'status')->get()
            ->groupBy('entity')->map(fn ($rows) => $rows->pluck('c', 'status'));

        return view('ops::integrations.akaunting', [
            'links' => $links,
            'labels' => $this->labels($links->getCollection()),
            'counts' => $base()->selectRaw('status, COUNT(*) c')->groupBy('status')->pluck('c', 'status'),
            'byEntity' => $byEntity,
            'entities' => self::ENTITIES,
            'lastSync' => $base()->where('status', 'synced')->max('synced_at'),
            'enabled' => AkauntingSync::enabled(),
            'problems' => AkauntingSync::make()->configurationErrors(),
            'host' => parse_url((string) config('pcfix.akaunting.base_url'), PHP_URL_HOST),
            'companyRemote' => config('pcfix.akaunting.company_id'),
        ]);
    }

    public function check()
    {
        try {
            AkauntingClient::fromConfig()->healthCheck();   // ping, then a company-scoped read
        } catch (AkauntingException $e) {
            return back()->withErrors(['akaunting' => 'Connection failed: ' . $e->getMessage()]);
        }

        return $this->done('Connected to Akaunting: credentials, API permission and company accepted.');
    }

    /** Re-run the sync of one record now, including records held for review (a deliberate, manual action). */
    public function retry(string $id)
    {
        $link = AkauntingLink::forCompanyOrFail($this->companyId(), $id);
        $sync = AkauntingSync::make();
        $cid = $this->companyId();

        try {
            match ($link->entity) {
                'contact' => $sync->syncClient(Client::withTrashed()->where('company_id', $cid)->findOrFail($link->local_id), true),
                'invoice' => $sync->syncInvoice(Invoice::withTrashed()->where('company_id', $cid)->findOrFail($link->local_id), true),
                'transaction' => $sync->syncPayment(Payment::withTrashed()->where('company_id', $cid)->findOrFail($link->local_id), true),
                default => throw AkauntingException::data('Credit notes are not synced; record them in Akaunting and mark this entry reviewed.'),
            };
        } catch (AkauntingException $e) {
            AuditLogger::log($cid, 'akaunting.retried', $link, ['entity' => $link->entity, 'ok' => false], $this->user()->id);

            return back()->withErrors(['akaunting' => Str::limit($e->getMessage(), 400)]);
        }

        AuditLogger::log($cid, 'akaunting.retried', $link, ['entity' => $link->entity, 'ok' => true], $this->user()->id);

        return $this->done('Synced to Akaunting and reconciled.');
    }

    /** Someone handled a held record in Akaunting by hand: release the hold (the next change syncs normally). */
    public function reviewed(string $id)
    {
        $link = AkauntingLink::forCompanyOrFail($this->companyId(), $id);

        abort_unless($link->onHold(), 422, 'Only records awaiting review can be marked reviewed.');

        $previous = $link->last_error;
        $link->status = 'reviewed';
        $link->last_error = 'Marked reviewed by ' . $this->user()->present()->name() . ' on ' . now()->format('M j, Y g:i A') . '. Was: ' . Str::limit((string) $previous, 400);
        $link->save();

        AuditLogger::log($this->companyId(), 'akaunting.reviewed', $link, ['entity' => $link->entity, 'reason' => Str::limit((string) $previous, 200)], $this->user()->id);

        return $this->done('Marked reviewed.');
    }

    /** Human labels for the local records on one page. */
    private function labels($links): array
    {
        $cid = $this->companyId();
        $ids = fn (string $entity) => $links->where('entity', $entity)->pluck('local_id')->filter()->unique()->all();
        $clients = Client::withTrashed()->where('company_id', $cid)->whereIn('id', $ids('contact'))->get()->keyBy('id');
        $invoices = Invoice::withTrashed()->where('company_id', $cid)->whereIn('id', $ids('invoice'))->pluck('number', 'id');
        $payments = Payment::withTrashed()->where('company_id', $cid)->whereIn('id', $ids('transaction'))->pluck('number', 'id');
        $credits = Credit::withTrashed()->where('company_id', $cid)->whereIn('id', $ids('credit'))->pluck('number', 'id');
        $txInvoiceId = fn ($l) => (int) Str::after($l->local_key, ':i');
        $txInvoices = Invoice::withTrashed()->where('company_id', $cid)->whereIn('id', $links->where('entity', 'transaction')->map($txInvoiceId)->all())->pluck('number', 'id');

        $out = [];

        foreach ($links as $l) {
            $out[$l->id] = match ($l->entity) {
                'contact' => 'Customer ' . ($clients[$l->local_id]?->present()->name() ?? '#' . $l->local_id),
                'invoice' => 'Invoice ' . ($invoices[$l->local_id] ?? '#' . $l->local_id),
                'transaction' => 'Payment ' . ($payments[$l->local_id] ?? '#' . $l->local_id) . ' → invoice ' . ($txInvoices[$txInvoiceId($l)] ?? '?'),
                'credit' => 'Credit note ' . ($credits[$l->local_id] ?? '#' . $l->local_id),
                default => $l->local_key,
            };
        }

        return $out;
    }
}
