<?php

namespace App\Services\Ops;

use App\Models\Client;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Quote;
use App\Models\Ops\BillingJob;
use App\Models\Ops\JobQuote;
use App\Models\Ops\Receipt;
use App\Utils\Traits\MakesHash;

/**
 * One JSON shape for billing records, shared by the REST API and the
 * integration events, so the other systems parse a single contract.
 * Ids are Invoice Ninja hashed ids.
 */
class BillingPayloads
{
    use MakesHash;

    public static function id(?int $id): ?string
    {
        return $id ? (new self())->encodePrimaryKey($id) : null;
    }

    public static function client(?Client $client): ?array
    {
        if (! $client) {
            return null;
        }

        $contact = $client->contacts->first();

        return [
            'id' => $client->hashed_id,
            'number' => $client->number,
            'name' => $client->present()->name(),
            'email' => $contact?->email,
            'phone' => $client->phone ?: $contact?->phone,
            'balance' => round((float) $client->balance, 2),
            'paid_to_date' => round((float) $client->paid_to_date, 2),
        ];
    }

    public static function invoiceStatus(Invoice $invoice): string
    {
        $status = match ((int) $invoice->status_id) {
            Invoice::STATUS_DRAFT => 'draft',
            Invoice::STATUS_SENT => 'unpaid',
            Invoice::STATUS_PARTIAL => 'partially_paid',
            Invoice::STATUS_PAID => 'paid',
            Invoice::STATUS_CANCELLED => 'cancelled',
            Invoice::STATUS_REVERSED => 'reversed',
            default => 'unknown',
        };

        if (in_array($status, ['unpaid', 'partially_paid'], true) && $invoice->due_date && $invoice->due_date < now()->toDateString()) {
            return 'overdue';
        }

        return $status;
    }

    public static function quoteStatus(Quote $quote): string
    {
        return match ((int) $quote->status_id) {
            Quote::STATUS_DRAFT => 'draft',
            Quote::STATUS_SENT => 'awaiting_approval',
            Quote::STATUS_APPROVED => 'approved',
            Quote::STATUS_CONVERTED => 'invoiced',
            Quote::STATUS_REJECTED => 'rejected',
            Quote::STATUS_CANCELLED => 'withdrawn',
            default => 'expired',
        };
    }

    public static function lines($lineItems): array
    {
        return collect((array) $lineItems)->map(fn ($l) => [
            'product_key' => $l->product_key ?? ($l['product_key'] ?? ''),
            'description' => $l->notes ?? ($l['notes'] ?? ''),
            'quantity' => (float) ($l->quantity ?? ($l['quantity'] ?? 0)),
            'unit_price' => round((float) ($l->cost ?? ($l['cost'] ?? 0)), 2),
            'line_total' => round((float) ($l->line_total ?? ((float) ($l['cost'] ?? 0) * (float) ($l['quantity'] ?? 0))), 2),
        ])->values()->all();
    }

    public static function quote(Quote $quote, ?JobQuote $link = null): array
    {
        return [
            'id' => $quote->hashed_id,
            'number' => $quote->number,
            'status' => self::quoteStatus($quote),
            'date' => $quote->date,
            'valid_until' => $quote->due_date,
            'amount' => round((float) $quote->amount, 2),
            'kind' => $link?->kind,
            'parent_quote_id' => self::id($link?->parent_quote_id),
            'reason' => $link?->reason,
            'approval' => $link && $link->decision ? [
                'decision' => $link->decision,
                'decided_at' => $link->decided_at?->toIso8601String(),
                'channel' => $link->decision_channel,
                'decided_by' => $link->decidedByLabel(),
                'notes' => $link->decision_notes,
            ] : null,
            'line_items' => self::lines($quote->line_items),
        ];
    }

    public static function invoice(Invoice $invoice, bool $withLines = true): array
    {
        $data = [
            'id' => $invoice->hashed_id,
            'number' => $invoice->number,
            'status' => self::invoiceStatus($invoice),
            'date' => $invoice->date,
            'due_date' => $invoice->due_date,
            'amount' => round((float) $invoice->amount, 2),
            'balance' => round((float) $invoice->balance, 2),
            'paid' => round((float) $invoice->amount - (float) $invoice->balance, 2),
            'po_number' => $invoice->po_number,
            'client_id' => self::id($invoice->client_id),
        ];

        if ($withLines) {
            $data['line_items'] = self::lines($invoice->line_items);
        }

        return $data;
    }

    public static function payment(Payment $payment, ?Receipt $receipt = null): array
    {
        $receipt ??= Receipt::query()->where('payment_id', $payment->id)->first();

        return [
            'id' => $payment->hashed_id,
            'number' => $payment->number,
            'date' => $payment->date,
            'amount' => round((float) $payment->amount, 2),
            'refunded' => round((float) $payment->refunded, 2),
            'type_id' => $payment->type_id,
            'method' => PaymentMethods::forPayment($payment, $receipt), // cash, bank_transfer, gcash, maya, check, card (null if unknown)
            'transaction_reference' => $payment->transaction_reference,
            'client_id' => self::id($payment->client_id),
            'receipt_number' => $receipt?->receipt_number,
            'invoices' => $payment->invoices->map(fn (Invoice $i) => [
                'id' => $i->hashed_id,
                'number' => $i->number,
                'applied' => round((float) $i->pivot->amount, 2),
                'balance' => round((float) $i->balance, 2),
                'status' => self::invoiceStatus($i),
            ])->values()->all(),
        ];
    }

    public static function receipt(Receipt $receipt): array
    {
        return [
            'id' => $receipt->hashed_id,
            'receipt_number' => $receipt->receipt_number,
            'payment_id' => self::id($receipt->payment_id),
            'client_id' => self::id($receipt->client_id),
            'amount' => round($receipt->amount, 2),
            'issued_at' => $receipt->issued_at?->toIso8601String(),
            'emailed_at' => $receipt->emailed_at?->toIso8601String(),
        ];
    }

    public static function job(BillingJob $job, bool $withQuotes = true): array
    {
        $data = [
            'id' => $job->hashed_id,
            'number' => $job->job_number,
            'external_system' => $job->external_system,
            'external_reference' => $job->external_reference,
            'title' => $job->title,
            'status' => $job->status,
            'repair_may_begin' => $job->status === 'approved',
            'client_id' => self::id($job->client_id),
            'completed_at' => $job->completed_at?->toIso8601String(),
            'invoice' => $job->invoice ? self::invoice($job->invoice, false) : null,
            'created_at' => $job->created_at?->toIso8601String(),
        ];

        if ($withQuotes) {
            $links = $job->jobQuotes()->with(['quote', 'decidedByContact', 'decidedByUser'])->get();
            $data['quotes'] = $links->filter(fn (JobQuote $l) => $l->quote)->map(fn (JobQuote $l) => self::quote($l->quote, $l))->values()->all();
            $data['approved_total'] = round($links->filter(fn (JobQuote $l) => $l->decision === 'approved')->sum(fn (JobQuote $l) => (float) $l->quote?->amount), 2);
        }

        return $data;
    }
}
