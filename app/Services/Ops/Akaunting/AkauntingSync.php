<?php

namespace App\Services\Ops\Akaunting;

use App\Models\Client;
use App\Models\Credit;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Ops\AkauntingLink;
use App\Models\Ops\IntegrationEvent;
use App\Models\Ops\Receipt;
use App\Services\Ops\PaymentMethods;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * One-way sync of billing records to Akaunting 3.2.x. Invoice Ninja is the source of truth.
 *
 * State based: each call pushes the CURRENT state of a customer, invoice or
 * payment, so repeated, late or out-of-order events are harmless.
 *
 *  Idempotency   ops_akaunting_links keeps the Akaunting id and a fingerprint of
 *                the last accepted payload (unchanged -> no API call). Before
 *                creating, the record is looked up by its external identifier
 *                (contact reference, invoice order_number, payment number), so a
 *                create that timed out after succeeding is adopted, not repeated.
 *  Verification  after every write the record is read back and reconciled;
 *                only a successful, matching result is marked "synced".
 *                Accepted-but-different values -> "mismatch".
 *  Safety        nothing is ever deleted or cancelled in Akaunting. Deletions,
 *                voids, refunds, credit notes and overpayments -> "needs_review".
 *                Held records (mismatch / needs_review) are not synced
 *                automatically again until retried from the console.
 *  Ordering      payments are processed one at a time per company.
 *  Mappings      category, items, taxes, accounts and payment methods come from
 *                configuration only; a missing mapping stops the sync.
 */
class AkauntingSync
{
    private const CENT = 0.005;

    public function __construct(private AkauntingClient $client) {}

    public static function make(): self
    {
        return new self(AkauntingClient::fromConfig());
    }

    public static function enabled(): bool
    {
        return (bool) config('pcfix.akaunting.enabled');
    }

    /** Problems that block every sync (connection settings + income category). */
    public function configurationErrors(): array
    {
        $errors = $this->client->configurationErrors();

        if (! ctype_digit((string) config('pcfix.akaunting.income_category_id'))) {
            $errors[] = 'AKAUNTING_INCOME_CATEGORY_ID must be set to an Akaunting income category id.';
        }

        return $errors;
    }

    /* ------------------------------------------------------------------ */
    /* Outbox delivery                                                     */
    /* ------------------------------------------------------------------ */

    /** Deliver one outbox row by syncing its subject's current state. Throws AkauntingException. */
    public function deliver(IntegrationEvent $row): void
    {
        $this->assertConfigured();

        $id = (int) $row->subject_id;

        match ($row->subject_type) {
            'Client' => ($c = Client::withTrashed()->find($id)) ? $this->syncClient($c) : null,
            'Invoice' => ($i = Invoice::withTrashed()->find($id)) ? $this->syncInvoice($i) : $this->purged($row->company_id, 'invoice', $id),
            'Payment' => ($p = Payment::withTrashed()->find($id)) ? $this->syncPayment($p) : $this->purged($row->company_id, 'transaction', $id),
            'Receipt' => ($r = Receipt::query()->find($id)) && $r->payment ? $this->syncPayment($r->payment) : null,
            'Credit' => ($cr = Credit::withTrashed()->find($id)) ? $this->flagCredit($cr) : null,
            default => null, // not an accounting record
        };
    }

    /* ------------------------------------------------------------------ */
    /* Customers -> contacts (type customer, reference = IN-CLIENT-<id>)   */
    /* ------------------------------------------------------------------ */

    public function syncClient(Client $client, bool $force = false): ?int
    {
        $this->assertConfigured();

        return $this->locked('contact:' . $client->id, function () use ($client, $force) {
            $link = AkauntingLink::for($client->company_id, 'contact', (string) $client->id, $client->id);
            $this->assertNotHeld($link, $force, "Customer {$client->present()->name()}");

            if ($client->is_deleted) {
                return $link->remote_id
                    ? throw $this->fail($link, AkauntingException::review('Customer deleted in billing. The Akaunting contact was left unchanged (synced records are never deleted automatically).'))
                    : $this->skip($link, 'Deleted customer, never synced.', $link->exists);
            }

            $client->loadMissing(['contacts', 'country']);

            try {
                $payload = AkauntingPayloads::contact($client);
            } catch (AkauntingException $e) {
                throw $this->fail($link, $e);
            }

            $fingerprint = AkauntingPayloads::fingerprint($payload);

            if ($link->remote_id && $link->status === 'synced' && $link->fingerprint === $fingerprint) {
                return $link->remote_id;
            }

            return $this->attempt($link, function () use ($link, $client, $payload, $fingerprint) {
                $note = null;

                try {
                    $remote = $this->upsertContact($link, $payload);
                } catch (AkauntingException $e) {
                    // Akaunting validates email (RFC + DNS, unique per type); the accounting copy can do without it.
                    if (! $e->hasFieldError('email')) {
                        throw $e;
                    }

                    $payload = AkauntingPayloads::contact($client, false);
                    $remote = $this->upsertContact($link, $payload);
                    $note = 'Synced without email: Akaunting rejected it (' . Str::limit(implode(' ', (array) $e->errors['email']), 150) . ').';
                }

                $id = (int) ($remote['id'] ?? 0) ?: throw new AkauntingException('Akaunting did not return a contact id.', true);
                $check = $this->client->find("contacts/{$id}") ?? throw new AkauntingException("Akaunting contact #{$id} could not be read back.", true);

                $differences = $this->differences([
                    'reference' => [$payload['reference'], $check['reference'] ?? null],
                    'name' => [$payload['name'], $check['name'] ?? null],
                    'type' => ['customer', $check['type'] ?? null],
                    'currency' => [$payload['currency_code'], $check['currency_code'] ?? null],
                ]);

                $this->remember($link, $id, null, $payload['reference']);

                if ($differences) {
                    throw AkauntingException::mismatch('Akaunting contact differs from billing: ' . implode('; ', $differences), ['differences' => $differences]);
                }

                $this->synced($link, $id, $fingerprint, null, $payload['reference'], ['note' => $note], $note);

                return $id;
            });
        });
    }

    private function upsertContact(AkauntingLink $link, array $payload): array
    {
        if ($link->remote_id) {
            try {
                return $this->client->put("contacts/{$link->remote_id}", $payload)['data'];
            } catch (AkauntingException $e) {
                if (! $e->isNotFound()) {
                    throw $e;
                }
            }
        }

        // Duplicate prevention: an Akaunting customer already carrying our reference is ours.
        $existing = collect($this->client->get('contacts', ['limit' => 100], AkauntingClient::term('reference', $payload['reference']))['data'] ?? [])
            ->first(fn ($c) => ($c['reference'] ?? null) === $payload['reference'] && ($c['type'] ?? 'customer') === 'customer');

        if ($existing) {
            return $this->client->put("contacts/{$existing['id']}", $payload)['data'];
        }

        return $this->client->post('contacts', $payload)['data'];
    }

    /* ------------------------------------------------------------------ */
    /* Invoices -> sales documents (order_number = IN-INVOICE-<id>)        */
    /* ------------------------------------------------------------------ */

    public function syncInvoice(Invoice $invoice, bool $force = false): ?int
    {
        $this->assertConfigured();

        return $this->locked('invoice:' . $invoice->id, function () use ($invoice, $force) {
            $link = AkauntingLink::for($invoice->company_id, 'invoice', (string) $invoice->id, $invoice->id);
            $this->assertNotHeld($link, $force, "Invoice {$invoice->number}");
            $status = (int) $invoice->status_id;

            $problem = match (true) {
                (bool) $invoice->is_deleted => 'Invoice deleted in billing.',
                $status === Invoice::STATUS_CANCELLED => 'Invoice cancelled in billing.',
                $status === Invoice::STATUS_REVERSED => 'Invoice reversed in billing (credit note).',
                $status === Invoice::STATUS_DRAFT => 'Invoice is a draft.',
                default => null,
            };

            if ($problem) {
                if (! $link->remote_id) {
                    // Drafts and invoices cancelled / deleted before they were issued are not accounting records.
                    return $this->skip($link, $problem . ' Not sent to Akaunting.', $link->exists);
                }

                throw $this->fail($link, AkauntingException::review($problem . ' The Akaunting invoice was left unchanged: deleting or cancelling it would also remove its payments. Review it in Akaunting.'));
            }

            $invoice->loadMissing(['client.contacts', 'client.country']);

            // Dependencies and mappings first; a failure is recorded on the invoice.
            try {
                $contactId = $this->syncClient($invoice->client) ?? throw AkauntingException::data("Customer of invoice {$invoice->number} is not in Akaunting.");
                $payload = AkauntingPayloads::document(
                    $invoice,
                    $contactId,
                    (int) config('pcfix.akaunting.income_category_id'),
                    fn (string $productKey) => $this->itemId($productKey),
                    fn (string $name, float $rate, bool $inclusive) => $this->taxId($name, $rate, $inclusive),
                );
            } catch (AkauntingException $e) {
                throw $this->fail($link, $e->hold ? AkauntingException::data("Customer of invoice {$invoice->number} awaits review: " . $e->getMessage()) : $e);
            }

            $fingerprint = AkauntingPayloads::fingerprint($payload);

            if ($link->remote_id && $link->status === 'synced' && $link->fingerprint === $fingerprint) {
                return $link->remote_id;
            }

            return $this->attempt($link, function () use ($link, $invoice, $payload, $fingerprint, $contactId) {
                $remote = $this->upsertDocument($link, $payload, $contactId);
                $id = (int) ($remote['id'] ?? 0) ?: throw new AkauntingException('Akaunting did not return a document id.', true);
                $this->remember($link, $id, $payload['document_number'], $payload['order_number']);

                $doc = $this->client->find("documents/{$id}") ?? throw new AkauntingException("Akaunting invoice #{$id} could not be read back.", true);
                $details = $this->reconcileInvoice($invoice, $payload, $doc, $contactId);

                if ($details['differences']) {
                    throw AkauntingException::mismatch("Invoice {$invoice->number}: Akaunting values differ from billing: " . implode('; ', $details['differences']), $details);
                }

                $this->synced($link, $id, $fingerprint, $payload['document_number'], $payload['order_number'], $details);

                return $id;
            });
        });
    }

    private function upsertDocument(AkauntingLink $link, array $payload, int $contactId): array
    {
        if ($link->remote_id) {
            try {
                return $this->client->put("documents/{$link->remote_id}", $payload)['data'];
            } catch (AkauntingException $e) {
                if (! $e->isNotFound()) {
                    throw $e;
                }
            }
        }

        // Duplicate prevention: an invoice already carrying our order_number is ours.
        $existing = $this->findDocumentByRef($payload['order_number']);

        if ($existing) {
            return $this->client->put("documents/{$existing['id']}", $payload)['data'];
        }

        try {
            return $this->client->post('documents', $payload)['data'];
        } catch (AkauntingException $e) {
            if (! $e->hasFieldError('document_number')) {
                throw $e;
            }

            $byNumber = $this->client->find('documents/' . rawurlencode($payload['document_number']));

            if ($byNumber && ($byNumber['order_number'] ?? null) === $payload['order_number']) {
                return $this->client->put("documents/{$byNumber['id']}", $payload)['data'];
            }

            throw AkauntingException::review("Akaunting already has an invoice numbered {$payload['document_number']} that did not come from this billing invoice. Resolve the duplicate number in Akaunting.");
        }
    }

    private function findDocumentByRef(string $ref): ?array
    {
        return collect($this->client->get('documents', ['limit' => 100], AkauntingClient::term('order_number', $ref))['data'] ?? [])
            ->first(fn ($d) => ($d['order_number'] ?? null) === $ref && ($d['type'] ?? 'invoice') === 'invoice');
    }

    /** Billing vs Akaunting values of one invoice. */
    private function reconcileInvoice(Invoice $invoice, array $payload, array $doc, int $contactId): array
    {
        $totals = collect($doc['totals']['data'] ?? $doc['totals'] ?? []);
        $sum = fn (string $code) => round((float) $totals->where('code', $code)->sum('amount'), 2);
        $akTotal = round((float) ($doc['amount'] ?? 0), 2);
        $akTax = $sum('tax');
        $billingTotal = round((float) $invoice->amount, 2);
        $billingTax = round((float) $invoice->total_taxes, 2);

        $billing = [
            'document_number' => $payload['document_number'],
            'order_number' => $payload['order_number'],
            'contact_id' => $contactId,
            'currency' => $payload['currency_code'],
            'lines' => count($payload['items']),
            'total_before_tax' => round($billingTotal - $billingTax, 2),
            'tax' => $billingTax,
            'total' => $billingTotal,
        ];

        $akaunting = [
            'document_number' => $doc['document_number'] ?? null,
            'order_number' => $doc['order_number'] ?? null,
            'contact_id' => isset($doc['contact_id']) ? (int) $doc['contact_id'] : null,
            'currency' => $doc['currency_code'] ?? null,
            'lines' => count($doc['items']['data'] ?? $doc['items'] ?? []),
            'total_before_tax' => round($akTotal - $akTax, 2),
            'tax' => $akTax,
            'total' => $akTotal,
            'sub_total' => $sum('sub_total'),
            'discount' => round($sum('item_discount') + $sum('discount'), 2),
        ];

        $pairs = [];

        foreach ($billing as $key => $value) {
            $pairs[$key] = [$value, $akaunting[$key]];
        }

        return ['billing' => $billing, 'akaunting' => $akaunting, 'differences' => $this->differences($pairs)];
    }

    /* ------------------------------------------------------------------ */
    /* Payments -> income transactions on the invoice                      */
    /* ------------------------------------------------------------------ */

    /**
     * Sync every invoice application of a payment, one company-wide payment at a time.
     *
     * @return array<string, int|null> local key => Akaunting transaction id
     */
    public function syncPayment(Payment $payment, bool $force = false): array
    {
        $this->assertConfigured();

        return Cache::lock(self::paymentLockKey($payment->company_id), 300)->block(max(1, (int) config('pcfix.akaunting.lock_wait', 120)), function () use ($payment, $force) {
            $payment = $payment->fresh(['invoices']) ?? $payment;
            $result = [];
            $current = [];
            $errors = [];

            foreach ($payment->invoices as $invoice) {
                $key = self::transactionKey($payment->id, $invoice->id);
                $current[] = $key;

                try {
                    $result[$key] = $this->syncApplication($payment, $invoice, $force);
                } catch (AkauntingException $e) {
                    $errors[] = $e;
                }
            }

            // Applications that disappeared from the payment after they were synced.
            AkauntingLink::query()->forCompany($payment->company_id)->where('entity', 'transaction')->where('local_id', $payment->id)
                ->whereNotIn('local_key', $current ?: ['-'])->whereNotNull('remote_id')->get()
                ->each(function (AkauntingLink $link) use (&$errors) {
                    if (! $link->onHold()) {
                        $errors[] = $this->fail($link, AkauntingException::review('This payment no longer applies to the invoice in billing. The Akaunting payment was left unchanged.'));
                    }
                });

            if ($errors) {
                throw $errors[0];
            }

            return $result;
        });
    }

    public static function paymentLockKey(int $company_id): string
    {
        return 'akaunting-sync:payments:' . $company_id;
    }

    public static function transactionKey(int $payment_id, int $invoice_id): string
    {
        return 'p' . $payment_id . ':i' . $invoice_id;
    }

    private function syncApplication(Payment $payment, Invoice $invoice, bool $force): ?int
    {
        $link = AkauntingLink::for($payment->company_id, 'transaction', self::transactionKey($payment->id, $invoice->id), $payment->id);
        $this->assertNotHeld($link, $force, "Payment {$payment->number}");

        $applied = round((float) $invoice->pivot->amount, 2);
        $refunded = round((float) $invoice->pivot->refunded, 2) > 0 || (float) $payment->refunded > 0
            || in_array((int) $payment->status_id, [Payment::STATUS_PARTIALLY_REFUNDED, Payment::STATUS_REFUNDED], true);

        if ($refunded) {
            throw $this->fail($link, AkauntingException::review("Payment {$payment->number} was refunded in billing. Refunds are not supported by the Akaunting integration; record it in Akaunting manually.", ['refunded' => round((float) $payment->refunded, 2)]));
        }

        $problem = match (true) {
            (bool) $payment->is_deleted => 'deleted',
            ! empty($invoice->pivot->deleted_at) => 'unapplied from the invoice',
            (int) $payment->status_id === Payment::STATUS_CANCELLED => 'voided',
            (int) $payment->status_id !== Payment::STATUS_COMPLETED => 'not completed (pending or failed)',
            (bool) $invoice->is_deleted => 'applied to a deleted invoice',
            $applied <= 0 => 'zero amount',
            default => null,
        };

        if ($problem) {
            return $link->remote_id
                ? throw $this->fail($link, AkauntingException::review("Payment {$payment->number} was {$problem} after it was synced. The Akaunting payment was left unchanged."))
                : $this->skip($link, "Payment {$problem}: not sent to Akaunting.", $link->exists);
        }

        $receipt = Receipt::query()->where('payment_id', $payment->id)->first();
        $methodKey = PaymentMethods::forPayment($payment, $receipt);

        if (! $methodKey) {
            throw $this->fail($link, AkauntingException::data("Payment {$payment->number}: payment method unknown (Invoice Ninja payment type {$payment->type_id}; GCash and Maya share one type). It cannot be mapped to an Akaunting account."));
        }

        try {
            $method = $this->methodFor($methodKey);
        } catch (AkauntingException $e) {
            throw $this->fail($link, $e);
        }

        try {
            $documentId = $this->syncInvoice($invoice->fresh() ?? $invoice);
        } catch (AkauntingException $e) {
            // The payment waits (failed, retried later); only the invoice itself is held for review.
            throw $this->fail($link, new AkauntingException("Invoice {$invoice->number} must be in Akaunting first: " . $e->getMessage(), $e->retryable, $e->status, [], null, [], $e->kind));
        }

        if (! $documentId) {
            return $this->skip($link, "Invoice {$invoice->number} is not in Akaunting.", $link->exists);
        }

        $contactId = (int) AkauntingLink::query()->forCompany($payment->company_id)->where('entity', 'contact')->where('local_key', (string) $invoice->client_id)->value('remote_id');
        $payload = AkauntingPayloads::transaction($payment, $invoice, $applied, $documentId, $contactId, (int) config('pcfix.akaunting.income_category_id'), $method, $receipt);
        $fingerprint = AkauntingPayloads::fingerprint($payload);

        if ($link->remote_id && $link->status === 'synced' && $link->fingerprint === $fingerprint) {
            return $link->remote_id;
        }

        if ($link->remote_id && isset($link->details['amount']) && abs((float) $link->details['amount'] - $applied) > self::CENT) {
            throw $this->fail($link, AkauntingException::review("Payment {$payment->number}: the amount changed after it was synced ({$link->details['amount']} -> {$applied}). The Akaunting payment was left unchanged."));
        }

        return $this->attempt($link, function () use ($link, $payment, $invoice, $payload, $fingerprint, $documentId, $applied) {
            $doc = $this->client->find("documents/{$documentId}") ?? throw new AkauntingException("Akaunting invoice #{$documentId} could not be read.", true);
            $existing = $this->findTransaction($doc, $payload, $link->remote_id);

            if ($existing) {
                // Ours already (earlier attempt or timeout): align descriptive fields, never re-create.
                $tx = $this->client->put("documents/{$documentId}/transactions/{$existing['id']}", $payload)['data'] ?? $existing;
            } else {
                $paid = $this->paidOn($doc);
                $remaining = round((float) ($doc['amount'] ?? 0) - $paid, 2);

                if ($applied - $remaining > self::CENT) {
                    throw AkauntingException::review(
                        "Overpayment: Akaunting invoice {$doc['document_number']} has {$remaining} left to pay but billing payment {$payment->number} applies {$applied}. Not sent; reconcile manually.",
                        ['akaunting_remaining' => $remaining, 'payment' => $applied, 'akaunting_paid' => $paid]
                    );
                }

                try {
                    $tx = $this->client->post("documents/{$documentId}/transactions", $payload)['data'];
                } catch (AkauntingException $e) {
                    if (! $e->hasFieldError('number')) {
                        throw $e;
                    }

                    $doc = $this->client->find("documents/{$documentId}") ?? throw $e;
                    $tx = $this->findTransaction($doc, $payload, null)
                        ?? throw AkauntingException::review("Akaunting payment number {$payload['number']} is used by another invoice. Resolve it in Akaunting.");
                }
            }

            $id = (int) ($tx['id'] ?? 0) ?: throw new AkauntingException('Akaunting did not return a transaction id.', true);
            $this->remember($link, $id, $payload['number'], $payload['reference']);

            // Read back: the payment and the invoice balance must match billing.
            $doc = $this->client->find("documents/{$documentId}") ?? throw new AkauntingException("Akaunting invoice #{$documentId} could not be read back.", true);
            $details = $this->reconcilePayment($invoice, $payload, $doc, $id, $link);

            if ($details['differences']) {
                throw AkauntingException::mismatch("Payment {$payment->number}: Akaunting values differ from billing: " . implode('; ', $details['differences']), $details);
            }

            $this->synced($link, $id, $fingerprint, $payload['number'], $payload['reference'], $details);

            return $id;
        });
    }

    private function findTransaction(array $doc, array $payload, ?int $remoteId): ?array
    {
        return collect($doc['transactions']['data'] ?? $doc['transactions'] ?? [])->first(
            fn ($t) => ($remoteId && (int) $t['id'] === $remoteId) || ($t['number'] ?? null) === $payload['number']
        );
    }

    private function paidOn(array $doc): float
    {
        return round((float) collect($doc['transactions']['data'] ?? $doc['transactions'] ?? [])->where('type', '!=', 'expense')->sum('amount'), 2);
    }

    private function reconcilePayment(Invoice $invoice, array $payload, array $doc, int $txId, AkauntingLink $link): array
    {
        $tx = collect($doc['transactions']['data'] ?? $doc['transactions'] ?? [])->first(fn ($t) => (int) $t['id'] === $txId);
        $akPaid = $this->paidOn($doc);

        // Billing amounts already confirmed in Akaunting for this invoice, plus this payment.
        $syncedOthers = AkauntingLink::query()->forCompany($invoice->company_id)->where('entity', 'transaction')
            ->where('local_key', 'like', '%:i' . $invoice->id)->where('id', '!=', (int) $link->id)
            ->where('status', 'synced')->get()->sum(fn ($l) => (float) ($l->details['amount'] ?? 0));
        $expectedPaid = round($syncedOthers + $payload['amount'], 2);

        $pairs = [
            'payment_amount' => [$payload['amount'], isset($tx['amount']) ? round((float) $tx['amount'], 2) : null],
            'payment_number' => [$payload['number'], $tx['number'] ?? null],
            'account_id' => [$payload['account_id'], isset($tx['account_id']) ? (int) $tx['account_id'] : null],
            'currency' => [$payload['currency_code'], $tx['currency_code'] ?? null],
            'paid_on_invoice' => [$expectedPaid, $akPaid],
        ];

        // When every billing payment of the invoice is in Akaunting, the remaining balances must agree.
        $active = $invoice->payments()->where('payments.is_deleted', false)->where('payments.status_id', Payment::STATUS_COMPLETED)
            ->whereNull('paymentables.deleted_at')->get();
        $allSynced = $active->every(fn ($p) => $p->id === (int) $link->local_id
            || AkauntingLink::query()->forCompany($invoice->company_id)->where('entity', 'transaction')->where('local_key', self::transactionKey($p->id, $invoice->id))->where('status', 'synced')->exists());

        $akBalance = round((float) ($doc['amount'] ?? 0) - $akPaid, 2);

        if ($allSynced) {
            $pairs['invoice_balance'] = [round((float) $invoice->fresh()->balance, 2), $akBalance];
        }

        return [
            'amount' => $payload['amount'],
            'akaunting_paid' => $akPaid,
            'akaunting_balance' => $akBalance,
            'akaunting_status' => $doc['status'] ?? null,
            'differences' => $this->differences($pairs),
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Credit notes: not supported, flagged                                */
    /* ------------------------------------------------------------------ */

    public function flagCredit(Credit $credit): void
    {
        if ((int) $credit->status_id === Credit::STATUS_DRAFT || $credit->is_deleted) {
            return;
        }

        $link = AkauntingLink::for($credit->company_id, 'credit', (string) $credit->id, $credit->id);

        if ($link->status !== 'needs_review') {
            $this->fail($link, AkauntingException::review(sprintf('Credit note %s (%s) was issued in billing. Credit notes are not synced to Akaunting; record it there manually if needed.', $credit->number, number_format((float) $credit->amount, 2))));
        }
    }

    /* ------------------------------------------------------------------ */
    /* Mappings (configuration only, never guessed)                        */
    /* ------------------------------------------------------------------ */

    /** "KEY=ID,KEY2=ID2" -> [normalised key => id] */
    public static function parseMap(?string $map): array
    {
        $out = [];

        foreach (preg_split('/[,;\n]+/', (string) $map) as $pair) {
            if (! str_contains($pair, '=')) {
                continue;
            }

            [$k, $v] = array_map('trim', explode('=', $pair, 2));

            if ($k !== '' && ctype_digit($v)) {
                $out[Str::lower($k)] = (int) $v;
            }
        }

        return $out;
    }

    public static function taxKey(string $name, float $rate): string
    {
        return Str::lower(trim($name)) . '@' . rtrim(rtrim(number_format($rate, 4, '.', ''), '0'), '.');
    }

    private function itemId(string $productKey): int
    {
        $map = self::parseMap(config('pcfix.akaunting.item_map'));
        $default = config('pcfix.akaunting.default_item_id');

        return $map[Str::lower($productKey)]
            ?? (ctype_digit((string) $default) ? (int) $default : null)
            ?? throw AkauntingException::config("no Akaunting item mapped for product '{$productKey}' (set AKAUNTING_ITEM_MAP or AKAUNTING_DEFAULT_ITEM_ID).");
    }

    private function taxId(string $name, float $rate, bool $inclusive): int
    {
        $env = $inclusive ? 'AKAUNTING_INCLUSIVE_TAX_MAP' : 'AKAUNTING_TAX_MAP';
        $key = self::taxKey($name, $rate);

        return self::parseMap(config('pcfix.akaunting.' . ($inclusive ? 'inclusive_tax_map' : 'tax_map')))[$key]
            ?? throw AkauntingException::config("no Akaunting tax mapped for billing tax '{$key}' ({$env}, e.g. \"{$key}=<tax id>\").");
    }

    private function methodFor(string $key): array
    {
        $m = (array) config('pcfix.akaunting.methods.' . $key);

        if (! ctype_digit((string) ($m['account_id'] ?? '')) || blank($m['payment_method'] ?? null)) {
            $suffix = ['bank_transfer' => 'BANK'][$key] ?? strtoupper($key);

            throw AkauntingException::config("no Akaunting account / payment method mapped for '{$key}' (AKAUNTING_ACCOUNT_{$suffix}_ID and AKAUNTING_METHOD_{$suffix}).");
        }

        return $m;
    }

    /* ------------------------------------------------------------------ */
    /* State helpers                                                       */
    /* ------------------------------------------------------------------ */

    private function assertConfigured(): void
    {
        if ($errors = $this->configurationErrors()) {
            throw AkauntingException::config(implode(' ', $errors));
        }
    }

    /** Held records are only synced again on a manual retry. */
    private function assertNotHeld(AkauntingLink $link, bool $force, string $label): void
    {
        if ($link->onHold() && ! $force) {
            throw new AkauntingException("{$label} awaits manual review in the Akaunting sync page: " . Str::limit((string) $link->last_error, 300));
        }
    }

    private function purged(int $company_id, string $entity, int $local_id): void
    {
        AkauntingLink::query()->forCompany($company_id)->where('entity', $entity)->where('local_id', $local_id)->whereNotNull('remote_id')->get()
            ->each(fn (AkauntingLink $l) => $this->fail($l, AkauntingException::review('Record purged in billing. The Akaunting record was left unchanged.')));
    }

    private function locked(string $key, callable $fn)
    {
        return Cache::lock('akaunting-sync:' . $key, 120)->block(60, $fn);
    }

    /** Run remote steps and record the attempt; failures are stored on the link and rethrown. */
    private function attempt(AkauntingLink $link, callable $fn)
    {
        $link->attempts++;
        $link->last_attempt_at = now();

        try {
            return $fn();
        } catch (AkauntingException $e) {
            throw $this->fail($link, $e);
        } catch (\Throwable $e) {
            Log::error('Akaunting sync error', ['entity' => $link->entity, 'local_key' => $link->local_key, 'error' => $e->getMessage()]);

            throw $this->fail($link, new AkauntingException('Unexpected error: ' . Str::limit($e->getMessage(), 300), true));
        }
    }

    private function fail(AkauntingLink $link, AkauntingException $e): AkauntingException
    {
        $link->status = $e->hold ?? 'failed';
        $link->last_error = Str::limit($e->getMessage(), 1000);
        $link->last_attempt_at ??= now();

        if ($e->details) {
            $link->details = $e->details;
        }

        $link->save();

        Log::warning('Akaunting sync ' . $link->status, ['entity' => $link->entity, 'local_key' => $link->local_key, 'retryable' => $e->retryable, 'error' => $link->last_error]);

        return $e;
    }

    /** Persist the remote identity as soon as it is known (before verification). */
    private function remember(AkauntingLink $link, int $remoteId, ?string $number, ?string $ref): void
    {
        $link->remote_id = $remoteId;
        $link->remote_number = $number ?? $link->remote_number;
        $link->external_ref = $ref ?? $link->external_ref;
        $link->save();
    }

    private function synced(AkauntingLink $link, int $remoteId, ?string $fingerprint, ?string $number, ?string $ref, array $details = [], ?string $note = null): void
    {
        $this->remember($link, $remoteId, $number, $ref);
        $link->fingerprint = $fingerprint;
        $link->status = 'synced';
        $link->details = array_filter($details, fn ($v) => $v !== null) ?: null;
        $link->last_error = $note;
        $link->synced_at = now();
        $link->save();

        Log::info('Akaunting sync ok', ['entity' => $link->entity, 'local_key' => $link->local_key, 'remote_id' => $remoteId]);
    }

    /** @return null always; records why nothing was sent when $record is true */
    private function skip(AkauntingLink $link, string $reason, bool $record = true): ?int
    {
        if ($record) {
            $link->status = 'skipped';
            $link->last_error = $reason;
            $link->save();
        }

        return null;
    }

    /** @param array<string, array{0:mixed, 1:mixed}> $pairs billing => akaunting */
    private function differences(array $pairs): array
    {
        $out = [];

        foreach ($pairs as $field => [$billing, $akaunting]) {
            $same = is_numeric($billing) && is_numeric($akaunting)
                ? abs((float) $billing - (float) $akaunting) < self::CENT
                : (string) $billing === (string) $akaunting;

            if (! $same) {
                $out[] = "{$field}: billing " . json_encode($billing) . ', Akaunting ' . json_encode($akaunting);
            }
        }

        return $out;
    }
}
