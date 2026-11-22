<?php

namespace App\Listeners\Ops;

use App\Libraries\MultiDB;
use App\Services\Ops\PaymentEvents;
use App\Services\Ops\ReceiptService;
use Illuminate\Support\Facades\Log;

/**
 * Any payment created in Invoice Ninja (online gateway, admin app, client
 * portal) -> official receipt issued automatically, billing jobs updated,
 * payment events published to the other systems.
 *
 * Invoice status, client balance and paid-to-date are handled by Invoice
 * Ninja's own payment engine; this listener does not duplicate them.
 * Payments recorded through PaymentRecorder are handled there instead.
 */
class PaymentReceivedListener
{
    public function handle($event): void
    {
        if (ReceiptService::autoIssueSuppressed()) {
            return;
        }

        try {
            MultiDB::setDb($event->company->db);

            $payment = $event->payment->fresh(['invoices', 'client.contacts']);

            app(ReceiptService::class)->issue($payment);
            app(PaymentEvents::class)->paymentReceived($payment);
        } catch (\Throwable $e) {
            Log::error('PCFix payment listener failed: ' . $e->getMessage(), ['payment_id' => $event->payment->id ?? null]);
        }
    }
}
