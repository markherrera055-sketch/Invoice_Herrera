<?php

namespace App\Services\Ops;

use App\Models\Payment;
use App\Models\Ops\OpsSequence;
use App\Models\Ops\Receipt;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Automatic official receipt issuance (TO-BE process 3).
 *
 * Every completed payment gets exactly one official receipt with a sequential
 * per-company number (OR-YYYY-00001), whether it came from an online gateway,
 * the Invoice Ninja admin app, the billing console or another system's API call.
 *
 * Invoice Ninja emails a payment receipt natively only when the client's
 * "online / manual payment notification" setting is on. Where it is off, the
 * receipt is emailed here (pcfix.receipts.auto_email), closing the
 * "some receipts require manual processing" gap.
 */
class ReceiptService
{
    /** Callers that issue the receipt themselves suppress the event-driven issuance. */
    private static int $suppressed = 0;

    public static function withoutAutoIssue(callable $fn)
    {
        self::$suppressed++;

        try {
            return $fn();
        } finally {
            self::$suppressed--;
        }
    }

    public static function autoIssueSuppressed(): bool
    {
        return self::$suppressed > 0;
    }

    /**
     * Issue (or return) the receipt for a payment.
     *
     * @param bool|null $email true = email it, false = do not, null = decide from
     *                         the native settings (email only if Invoice Ninja did not)
     * @param string|null $method billing payment method key (cash, gcash, maya, ...);
     *                            derived from the payment type when not given
     */
    public function issue(Payment $payment, ?bool $email = null, ?string $method = null): ?Receipt
    {
        if (! in_array((int) $payment->status_id, [Payment::STATUS_COMPLETED, Payment::STATUS_PARTIALLY_REFUNDED], true) || $payment->is_deleted || (float) $payment->amount <= 0) {
            return null;
        }

        $existing = Receipt::query()->where('payment_id', $payment->id)->first();

        $method = PaymentMethods::isKnown($method) ? $method : PaymentMethods::fromType((int) $payment->type_id);

        if ($existing) {
            if (! $existing->method && $method) {
                $existing->method = $method;
                $existing->save();
            }

            return $existing;
        }

        try {
            $receipt = DB::transaction(function () use ($payment, $method) {
                $receipt = new Receipt();
                $receipt->company_id = $payment->company_id;
                $receipt->payment_id = $payment->id;
                $receipt->client_id = $payment->client_id;
                $receipt->receipt_number = OpsSequence::next($payment->company_id, (string) config('pcfix.receipts.prefix', 'OR'));
                $receipt->amount = (float) $payment->amount;
                $receipt->currency_id = $payment->currency_id ?: null;
                $receipt->method = $method;
                $receipt->issued_at = now();
                $receipt->save();

                return $receipt;
            });
        } catch (QueryException $e) {
            if (($e->errorInfo[1] ?? null) == 1062) {
                return Receipt::query()->where('payment_id', $payment->id)->first(); // issued concurrently
            }

            throw $e;
        }

        $this->deliver($receipt, $payment, $email);

        AuditLogger::log($payment->company_id, 'receipt.issued', $receipt, ['payment' => $payment->number, 'amount' => round((float) $payment->amount, 2), 'emailed' => $receipt->email_channel]);

        IntegrationHub::emit($payment->company, 'receipt.issued', [
            'receipt' => BillingPayloads::receipt($receipt),
            'payment' => BillingPayloads::payment($payment->fresh(['invoices']), $receipt),
        ], $receipt);

        return $receipt;
    }

    /** Re-send the receipt email on request (console "Email receipt"). */
    public function resend(Receipt $receipt): void
    {
        $payment = $receipt->payment;

        if ($payment && $this->hasEmailContact($payment)) {
            $payment->service()->sendEmail();
            $receipt->emailed_at = now();
            $receipt->email_channel = 'pcfix';
            $receipt->save();
        }
    }

    private function deliver(Receipt $receipt, Payment $payment, ?bool $email): void
    {
        if ($email === null) {
            if ($this->nativeEmailed($payment)) {
                $receipt->emailed_at = now();
                $receipt->email_channel = 'native';
                $receipt->save();

                return;
            }

            $email = (bool) config('pcfix.receipts.auto_email');
        }

        if ($email && $this->hasEmailContact($payment)) {
            try {
                $payment->service()->sendEmail();
                $receipt->emailed_at = now();
                $receipt->email_channel = 'pcfix';
            } catch (\Throwable $e) {
                Log::warning('PCFix receipt email failed: ' . $e->getMessage());
                $receipt->email_channel = 'none';
            }
        } else {
            $receipt->email_channel = 'none';
        }

        $receipt->save();
    }

    /**
     * Whether Invoice Ninja itself emailed (or will email) the payment receipt.
     * Mirrors PaymentRepository / BaseDriver: online payments follow
     * client_online_payment_notification, manual ones client_manual_payment_notification
     * unless the request explicitly set email_receipt.
     */
    private function nativeEmailed(Payment $payment): bool
    {
        $client = $payment->client;

        if (! $client) {
            return false;
        }

        if ($payment->company_gateway_id) {
            return (bool) $client->getSetting('client_online_payment_notification');
        }

        if (! app()->runningInConsole() && request()->has('email_receipt')) {
            return filter_var(request()->input('email_receipt'), FILTER_VALIDATE_BOOLEAN);
        }

        return (bool) $client->getSetting('client_manual_payment_notification');
    }

    private function hasEmailContact(Payment $payment): bool
    {
        return (bool) $payment->client?->contacts->first(fn ($c) => $c->email && $c->send_email && ! $c->is_locked);
    }
}
