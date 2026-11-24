<?php

namespace App\Listeners\Ops;

use App\Libraries\MultiDB;
use App\Models\Invoice;
use App\Models\Ops\AkauntingLink;
use App\Services\Ops\Akaunting\AkauntingSync;
use App\Services\Ops\BillingPayloads;
use App\Services\Ops\IntegrationHub;
use Illuminate\Support\Facades\Log;

/**
 * Native Invoice Ninja changes that the billing events do not cover
 * (customer edits, invoice edits / cancellation / deletion, payment edits,
 * refunds, voids, deletions, credit notes) -> outbox rows for the Akaunting
 * target only. AkauntingSync decides what to send; deletions, cancellations,
 * refunds, voids and credit notes are flagged for manual review, never applied.
 *
 * Created invoices, received payments and issued receipts already reach
 * Akaunting through the existing billing events (invoice.created,
 * payment.received, receipt.issued). Other systems' webhook contracts are
 * unchanged. Never throws into Invoice Ninja's flow.
 */
class AkauntingSyncListener
{
    private const EVENTS = [
        \App\Events\Client\ClientWasCreated::class => 'customer.created',
        \App\Events\Client\ClientWasUpdated::class => 'customer.updated',
        \App\Events\Client\ClientWasDeleted::class => 'customer.deleted',
        \App\Events\Client\ClientWasRestored::class => 'customer.restored',
        \App\Events\Invoice\InvoiceWasUpdated::class => 'invoice.updated',
        \App\Events\Invoice\InvoiceWasMarkedSent::class => 'invoice.sent',
        \App\Events\Invoice\InvoiceWasCancelled::class => 'invoice.cancelled',
        \App\Events\Invoice\InvoiceWasReversed::class => 'invoice.reversed',
        \App\Events\Invoice\InvoiceWasDeleted::class => 'invoice.deleted',
        \App\Events\Invoice\InvoiceWasRestored::class => 'invoice.restored',
        \App\Events\Payment\PaymentWasUpdated::class => 'payment.updated',
        \App\Events\Payment\PaymentWasRefunded::class => 'payment.refunded',
        \App\Events\Payment\PaymentWasVoided::class => 'payment.voided',
        \App\Events\Payment\PaymentWasDeleted::class => 'payment.deleted',
        \App\Events\Payment\PaymentWasRestored::class => 'payment.restored',
        \App\Events\Credit\CreditWasCreated::class => 'credit.created',
        \App\Events\Credit\CreditWasMarkedSent::class => 'credit.sent',
    ];

    /** @return string[] event classes this listener handles */
    public static function events(): array
    {
        return array_keys(self::EVENTS);
    }

    public function handle($event): void
    {
        if (! AkauntingSync::enabled()) {
            return;
        }

        try {
            MultiDB::setDb($event->company->db);

            $name = self::EVENTS[get_class($event)] ?? null;

            if (! $name) {
                return;
            }

            [$subject, $data] = match (true) {
                isset($event->client) => [$event->client, ['client' => BillingPayloads::client($event->client)]],
                isset($event->invoice) => [$event->invoice, ['invoice' => BillingPayloads::invoice($event->invoice, false)]],
                isset($event->credit) => [$event->credit, ['credit' => ['id' => $event->credit->hashed_id, 'number' => $event->credit->number, 'amount' => round((float) $event->credit->amount, 2)]]],
                isset($event->payment) => [$event->payment, ['payment' => ['id' => $event->payment->hashed_id, 'number' => $event->payment->number, 'amount' => round((float) $event->payment->amount, 2), 'refunded' => round((float) $event->payment->refunded, 2)]]],
                default => [null, []],
            };

            if (! $subject || $this->irrelevant($subject)) {
                return;
            }

            IntegrationHub::emit($event->company, $name, $data, $subject, ['akaunting']);
        } catch (\Throwable $e) {
            Log::error('PCFix Akaunting listener failed: ' . $e->getMessage(), ['event' => get_class($event)]);
        }
    }

    /** Edits of drafts that were never synced do not concern the accounting system. */
    private function irrelevant($subject): bool
    {
        return $subject instanceof Invoice
            && (int) $subject->status_id === Invoice::STATUS_DRAFT
            && ! $subject->is_deleted
            && ! AkauntingLink::query()->forCompany($subject->company_id)->where('entity', 'invoice')->where('local_key', (string) $subject->id)->whereNotNull('remote_id')->exists();
    }
}
