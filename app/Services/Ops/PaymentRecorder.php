<?php

namespace App\Services\Ops;

use App\Factory\PaymentFactory;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use App\Repositories\PaymentRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * Payment recording / synchronization (TO-BE process 3).
 *
 * Payments received outside an online gateway (cash at the counter, GCash /
 * Maya, bank transfer) or reported by another system are recorded through
 * Invoice Ninja's PaymentRepository, so invoice balance and status, client
 * balance, paid-to-date, ledger and activity update natively.
 *
 * Idempotent on the transaction reference: the same GCash / bank reference
 * is never recorded twice (prevents duplicate payment records).
 */
class PaymentRecorder
{
    public function __construct(private ReceiptService $receipts) {}

    /**
     * @param array{amount: float, method: string, transaction_reference?: ?string, date?: ?string, notes?: ?string, email_receipt?: bool, amount_precision?: int} $data
     *
     * @return array{0: Payment, 1: bool} [payment, created]
     */
    public function record(Invoice $invoice, User $by, array $data): array
    {
        $method = config('pcfix.payment_methods.' . ($data['method'] ?? ''));

        if (! $method) {
            throw ValidationException::withMessages(['method' => 'Unknown payment method.']);
        }

        $reference = trim((string) ($data['transaction_reference'] ?? ''));

        if ($reference === '' && $data['method'] !== 'cash') {
            throw ValidationException::withMessages(['transaction_reference' => 'Enter the transaction / reference number for non-cash payments.']);
        }

        // Serialise recording for the same reference (double clicks, API retries).
        $lock = Cache::lock('pcfix-payment:' . $invoice->company_id . ':' . ($reference ?: 'inv' . $invoice->id), 15);
        $precision = max(0, min(6, (int) ($data['amount_precision'] ?? 2)));

        return $lock->block(10, function () use ($invoice, $by, $data, $method, $reference, $precision) {
            if ($reference !== '' && ($existing = $this->findByReference($invoice->company_id, $reference))) {
                if (! $existing->invoices->contains('id', $invoice->id)) {
                    throw ValidationException::withMessages(['transaction_reference' => "Reference {$reference} was already used for payment {$existing->number} on another invoice."]);
                }

                return [$existing, false];
            }

            $invoice = $invoice->fresh();

            if ($invoice->is_deleted || ! in_array((int) $invoice->status_id, [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL], true)) {
                throw ValidationException::withMessages(['invoice' => "Invoice {$invoice->number} is not open for payment."]);
            }

            $amount = round((float) $data['amount'], $precision);

            if ($amount <= 0) {
                throw ValidationException::withMessages(['amount' => 'The amount must be greater than zero.']);
            }

            if ($amount > round((float) $invoice->balance, $precision)) {
                throw ValidationException::withMessages(['amount' => 'The amount exceeds the invoice balance of ' . number_format((float) $invoice->balance, $precision) . '.']);
            }

            $payment = ReceiptService::withoutAutoIssue(fn () => app(PaymentRepository::class)->save([
                'client_id' => $invoice->client_id,
                'amount' => $amount,
                'date' => $data['date'] ?? now()->toDateString(),
                'type_id' => (string) $method['type_id'],
                'transaction_reference' => $reference !== '' ? $reference : null,
                'private_notes' => trim(($method['label'] ?? '') . ' ' . ($data['notes'] ?? '')),
                'invoices' => [['invoice_id' => $invoice->id, 'amount' => $amount]],
                'email_receipt' => 'false',
            ], PaymentFactory::create($invoice->company_id, $by->id, $invoice->client_id)));

            $payment = $payment->fresh(['invoices', 'client.contacts']);

            AuditLogger::log($invoice->company_id, 'payment.recorded', $payment, ['invoice' => $invoice->number, 'amount' => $amount, 'method' => $data['method'], 'reference' => $reference], $by->id);

            // Receipt after the payment exists; the PaymentWasCreated listener skipped it.
            // Invoice Ninja was told not to email (email_receipt=false), so the choice is ours.
            // The method key is kept on the receipt: GCash and Maya share one payment type.
            $this->receipts->issue($payment, array_key_exists('email_receipt', $data) ? (bool) $data['email_receipt'] : (bool) config('pcfix.receipts.auto_email'), $data['method']);

            app(PaymentEvents::class)->paymentReceived($payment);

            return [$payment, true];
        });
    }

    public function findByReference(int $company_id, string $reference): ?Payment
    {
        return Payment::query()
            ->where('company_id', $company_id)
            ->where('is_deleted', false)
            ->where('transaction_reference', $reference)
            ->with('invoices')
            ->first();
    }
}
