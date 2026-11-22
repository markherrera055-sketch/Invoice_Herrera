<?php

namespace App\Services\Ops;

use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Ops\BillingJob;

/**
 * After a payment exists (any source): update billing jobs, publish
 * payment.received / invoice.paid to the other systems, notify billing staff.
 */
class PaymentEvents
{
    public function __construct(private BillingJobService $jobs) {}

    public function paymentReceived(Payment $payment): void
    {
        $payment = $payment->fresh(['invoices', 'client.contacts', 'company']);
        $jobs = collect();

        foreach ($payment->invoices as $invoice) {
            $this->jobs->onInvoicePayment($invoice);
            $jobs = $jobs->merge(BillingJob::query()->forCompany($payment->company_id)->where('invoice_id', $invoice->id)->get());

            if ((int) $invoice->status_id === Invoice::STATUS_PAID) {
                IntegrationHub::emit($payment->company, 'invoice.paid', [
                    'invoice' => BillingPayloads::invoice($invoice, false),
                    'client' => BillingPayloads::client($payment->client),
                    'jobs' => $jobs->where('invoice_id', $invoice->id)->map(fn ($j) => BillingPayloads::job($j, false))->values()->all(),
                ], $invoice);
            }
        }

        IntegrationHub::emit($payment->company, 'payment.received', [
            'payment' => BillingPayloads::payment($payment),
            'client' => BillingPayloads::client($payment->client),
            'jobs' => $jobs->map(fn ($j) => BillingPayloads::job($j, false))->values()->all(),
        ], $payment);

        $invoices = $payment->invoices->pluck('number')->implode(', ');

        OpsNotifier::staff(
            $payment->company,
            'billing.view',
            'payment_received',
            'pay' . $payment->id,
            "Payment received: {$payment->number}",
            "{$payment->client?->present()->name()} paid " . number_format((float) $payment->amount, 2) . ($invoices ? " on invoice {$invoices}." : '.'),
            route('ops.billing.index', ['bucket' => 'paid']),
            email: false,
        );
    }
}
