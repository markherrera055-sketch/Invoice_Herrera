<?php

namespace Tests\Feature\PCFix;

use App\Factory\InvoiceItemFactory;
use App\Models\Client;
use App\Models\Credit;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentType;
use App\Models\Ops\AkauntingLink;
use App\Models\Ops\IntegrationEvent;
use App\Models\Ops\Receipt;
use App\Repositories\InvoiceRepository;
use App\Services\Ops\Akaunting\AkauntingException;
use App\Services\Ops\Akaunting\AkauntingPayloads;
use App\Services\Ops\Akaunting\AkauntingSync;
use App\Services\Ops\BillingPayloads;
use App\Services\Ops\IntegrationHub;
use App\Services\Ops\PaymentMethods;
use App\Services\Ops\PaymentRecorder;
use App\Utils\Ninja;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Session;
use Tests\MockAccountData;
use Tests\TestCase;

/**
 * One-way Invoice Ninja -> Akaunting sync, against an in-memory stand-in for
 * the Akaunting 3.2.4 API (FakeAkaunting). No real server is called and no
 * real accounting record is created.
 */
class AkauntingIntegrationTest extends TestCase
{
    use DatabaseTransactions;
    use MockAccountData;
    use PCFixTestHelpers;

    private const URL = 'https://akaunting.pcfix.test';

    protected function setUp(): void
    {
        parent::setUp();
        Session::start();
        Model::reguard();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->makeTestData();
        Http::preventStrayRequests();
    }

    private function enableAkaunting(array $override = []): FakeAkaunting
    {
        config(['pcfix.akaunting' => array_replace_recursive(config('pcfix.akaunting'), [
            'enabled' => true,
            'base_url' => self::URL . '/api/',
            'username' => 'api@pcfix.test',
            'password' => 'test-only-secret',
            'company_id' => '1',
            'income_category_id' => '3',
            'item_map' => 'LABOR=21, SSD-512=22',
            'default_item_id' => null,
            'tax_map' => 'VAT@12=7',
            'inclusive_tax_map' => 'VAT@12=8',
            'deliver_immediately' => true,
            'lock_wait' => 1,
            'methods' => [
                'cash' => ['account_id' => '1', 'payment_method' => 'offline-payments.cash.1'],
                'bank_transfer' => ['account_id' => '2', 'payment_method' => 'offline-payments.bank_transfer.2'],
                'gcash' => ['account_id' => '3', 'payment_method' => 'offline-payments.gcash.3'],
                'maya' => ['account_id' => '4', 'payment_method' => 'offline-payments.maya.4'],
                'check' => ['account_id' => '2', 'payment_method' => 'offline-payments.check.5'],
                'card' => ['account_id' => '2', 'payment_method' => 'offline-payments.card.6'],
            ],
        ], $override)]);

        return FakeAkaunting::install();
    }

    private function sync(): AkauntingSync
    {
        return AkauntingSync::make();
    }

    private function link(string $entity, string $key): ?AkauntingLink
    {
        return AkauntingLink::query()->forCompany($this->company->id)->where('entity', $entity)->where('local_key', $key)->first();
    }

    private function txKey(Payment $p, Invoice $i): string
    {
        return AkauntingSync::transactionKey($p->id, $i->id);
    }

    /** Draft invoice: LABOR 1000 + SSD-512 2 x 2500 less 10% with 12% VAT = 6040. */
    private function taxedInvoice(Client $client, string $secondKey = 'SSD-512'): Invoice
    {
        $a = InvoiceItemFactory::create();
        $a->product_key = 'LABOR';
        $a->notes = 'Diagnostics and repair labor';
        $a->cost = 1000;
        $a->quantity = 1;
        $a->type_id = '2';

        $b = InvoiceItemFactory::create();
        $b->product_key = $secondKey;
        $b->notes = "SSD 512GB\nwith cloning";
        $b->cost = 2500;
        $b->quantity = 2;
        $b->discount = 10;
        $b->tax_name1 = 'VAT';
        $b->tax_rate1 = 12;
        $b->type_id = '1';

        $invoice = Invoice::factory()->create([
            'company_id' => $this->company->id, 'user_id' => $this->user->id, 'client_id' => $client->id,
            'status_id' => Invoice::STATUS_DRAFT, 'is_amount_discount' => false, 'discount' => 0,
            'tax_name1' => '', 'tax_rate1' => 0, 'tax_name2' => '', 'tax_rate2' => 0, 'tax_name3' => '', 'tax_rate3' => 0,
            'custom_surcharge1' => 0, 'custom_surcharge2' => 0, 'custom_surcharge3' => 0, 'custom_surcharge4' => 0,
            'uses_inclusive_taxes' => false, 'line_items' => [$a, $b], 'number' => 'AK-' . random_int(10000, 99999),
            'date' => '2026-11-20', 'due_date' => '2026-11-30', 'exchange_rate' => 1,
        ]);

        (new InvoiceRepository())->save([], $invoice);

        return $invoice->calc()->getInvoice()->fresh();
    }

    private function issued(Client $client, string $secondKey = 'SSD-512'): Invoice
    {
        return $this->taxedInvoice($client, $secondKey)->service()->markSent()->save()->fresh();
    }

    private function pay(Invoice $invoice, float $amount, string $method, ?string $ref = null): Payment
    {
        $this->actAs($this->user);
        [$payment] = app(PaymentRecorder::class)->record($invoice->fresh(), $this->user, ['amount' => $amount, 'method' => $method, 'transaction_reference' => $ref ?? strtoupper($method) . '-' . random_int(1000, 9999), 'email_receipt' => false]);

        return $payment->fresh(['invoices']);
    }

    private function lastRow(string $subjectType, int $id): IntegrationEvent
    {
        return IntegrationEvent::query()->where('target', 'akaunting')->where('subject_type', $subjectType)->where('subject_id', $id)->latest('id')->firstOrFail();
    }

    /* ------------------------------------------------------------------ */
    /* Configuration (17, 18, 19)                                          */
    /* ------------------------------------------------------------------ */

    /** 17. Disabled integration */
    public function test_disabled_integration_queues_and_sends_nothing(): void
    {
        Http::fake();
        $client = $this->customer();
        $invoice = $this->issued($client);
        event(new \App\Events\Invoice\InvoiceWasUpdated($invoice, $this->company, Ninja::eventVars($this->user->id)));
        $this->pay($invoice, 100, 'cash');

        $this->assertArrayNotHasKey('akaunting', IntegrationHub::targetsFor('invoice.created'));
        $this->assertFalse(IntegrationEvent::query()->where('target', 'akaunting')->exists());
        $this->assertSame(0, AkauntingLink::query()->count());
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'akaunting') || str_contains($r->url(), '52.63.128.244'));

        $this->expectException(AkauntingException::class);
        $this->sync()->syncClient($client);
    }

    /** 18, 19. Missing credentials / company id; plain HTTP refused before any request */
    public function test_missing_credentials_company_or_https_stop_before_any_request(): void
    {
        $this->enableAkaunting(['username' => null, 'company_id' => null, 'base_url' => 'http://52.63.128.244/api/']);
        $client = $this->customer();

        $errors = implode(' | ', $this->sync()->configurationErrors());
        $this->assertStringContainsString('AKAUNTING_USERNAME and AKAUNTING_PASSWORD', $errors);
        $this->assertStringContainsString('AKAUNTING_COMPANY_ID', $errors);
        $this->assertStringContainsString('https://', $errors);

        IntegrationHub::emit($this->company, 'customer.updated', [], $client, ['akaunting']);
        $row = $this->lastRow('Client', $client->id);
        $this->assertSame('failed', $row->status);
        $this->assertSame(1, (int) $row->attempts);           // not retried: a retry cannot fix configuration
        $this->assertStringNotContainsString('test-only-secret', (string) $row->last_error);
        $this->assertSame(0, count(Http::recorded()));

        // A localhost test instance may use http; any other host may not.
        config(['pcfix.akaunting.username' => 'api@pcfix.test', 'pcfix.akaunting.company_id' => '1', 'pcfix.akaunting.base_url' => 'http://localhost:8080']);
        $this->assertSame([], $this->sync()->configurationErrors());
    }

    /* ------------------------------------------------------------------ */
    /* Customers (1, 2, 3)                                                 */
    /* ------------------------------------------------------------------ */

    /** 1. Successful customer creation with the agreed headers, scope and reference */
    public function test_customer_is_created_with_contract_headers_scope_and_reference(): void
    {
        $fake = $this->enableAkaunting();
        $client = $this->customer(['email' => 'Maria.Santos@Example.com']);

        $id = $this->sync()->syncClient($client);

        Http::assertSent(fn ($r) => $r->method() === 'POST'
            && str_starts_with($r->url(), self::URL . '/api/contacts?')
            && str_contains(urldecode($r->url()), 'search=type:customer')
            && $r->hasHeader('Authorization', 'Basic ' . base64_encode('api@pcfix.test:test-only-secret'))
            && $r->hasHeader('X-Company', '1')
            && $r->hasHeader('Accept', 'application/json')
            && ! str_contains($r->url(), 'company_id=')
            && $r['type'] === 'customer'
            && $r['reference'] === 'IN-CLIENT-' . $client->hashed_id
            && $r['email'] === 'maria.santos@example.com');

        $link = $this->link('contact', (string) $client->id);
        $this->assertSame('synced', $link->status);
        $this->assertSame($id, $link->remote_id);
        $this->assertSame('IN-CLIENT-' . $client->hashed_id, $link->external_ref);
        $this->assertNotNull($link->synced_at);
        $this->assertSame(1, $fake->count('GET', '#^contacts/' . $id . '$#'));   // read back before "synced"
        $this->assertSame([], $fake->violations);
    }

    /** 2, 3. Existing customer updated; duplicates prevented (retries, earlier timed-out creates) */
    public function test_existing_customer_is_updated_and_never_duplicated(): void
    {
        $fake = $this->enableAkaunting();
        $client = $this->customer();

        // Created earlier but the response was lost: found by reference, not re-created.
        $fake->contacts[500] = ['id' => 500, 'type' => 'customer', 'name' => 'Old name', 'reference' => 'IN-CLIENT-' . $client->hashed_id, 'currency_code' => 'USD'];
        $this->assertSame(500, $this->sync()->syncClient($client));
        $this->assertSame(0, $fake->count('POST', '#^contacts$#'));
        $this->assertCount(1, $fake->contacts);

        // Unchanged: no call at all. Changed: PUT on the same contact.
        $this->sync()->syncClient($client->fresh());
        $this->assertSame(1, $fake->count('PUT', '#^contacts/500$#'));

        $client->name = 'Maria Santos Repair Shop';
        $client->save();
        $this->sync()->syncClient($client->fresh());
        $this->assertSame(2, $fake->count('PUT', '#^contacts/500$#'));
        $this->assertSame('Maria Santos Repair Shop', $fake->contacts[500]['name']);
        $this->assertCount(1, $fake->contacts);

        // Akaunting rejects the email (DNS check): synced without it, noted.
        $other = $this->customer(['email' => 'x@no-mx.test']);
        $fake->rejectEmails = true;
        $id = $this->sync()->syncClient($other);
        $this->assertArrayNotHasKey('email', $fake->contacts[$id]);
        $this->assertStringContainsString('without email', $this->link('contact', (string) $other->id)->last_error);

        // Deleting the customer never deletes or disables the Akaunting contact.
        $client->is_deleted = true;
        $client->save();
        $this->assertThrows(fn () => $this->sync()->syncClient($client->fresh()), AkauntingException::class);
        $this->assertSame('needs_review', $this->link('contact', (string) $client->id)->status);
        $this->assertArrayHasKey(500, $fake->contacts);
        $this->assertSame([], $fake->violations);
    }

    /* ------------------------------------------------------------------ */
    /* Invoices (4, 5, 6, 12)                                              */
    /* ------------------------------------------------------------------ */

    /** 4, 5, 6. Invoice created with mapped items and tax ids, read back and reconciled */
    public function test_issued_invoice_is_created_with_mapped_items_and_taxes_and_reconciled(): void
    {
        $client = $this->customer();
        $draft = $this->taxedInvoice($client);
        $lost = $this->issued($client);
        $clash = $this->issued($client);
        $fake = $this->enableAkaunting();

        $this->assertNull($this->sync()->syncInvoice($draft));     // drafts are never sent
        $this->assertNull($this->link('invoice', (string) $draft->id));
        $this->assertSame(0, count(Http::recorded()));

        $invoice = $draft->service()->markSent()->save()->fresh();
        $docId = $this->sync()->syncInvoice($invoice);
        $doc = $fake->documents[$docId];

        $this->assertSame($invoice->number, $doc['document_number']);
        $this->assertSame('IN-INVOICE-' . $invoice->hashed_id, $doc['order_number']);
        $this->assertSame('invoice', $doc['type']);
        $this->assertSame('2026-11-20 12:00:00', $doc['issued_at']);
        $this->assertSame('2026-11-30 12:00:00', $doc['due_at']);
        $this->assertSame(3, $doc['category_id']);
        $this->assertSame([21, 22], array_column($doc['items'], 'item_id'));     // mapped catalogue items, none created
        $this->assertSame("SSD 512GB\nwith cloning", $doc['items'][1]['description']);
        $this->assertEquals(2, $doc['items'][1]['quantity']);
        $this->assertEquals(2500, $doc['items'][1]['price']);
        $this->assertSame('percentage', $doc['items'][1]['discount_type']);
        $this->assertSame([7], $doc['items'][1]['tax_ids']);                    // Akaunting tax id from AKAUNTING_TAX_MAP
        $this->assertArrayNotHasKey('tax_rates', $doc['items'][1]);
        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_contains(urldecode($r->url()), 'documents?search=type:invoice'));

        $link = $this->link('invoice', (string) $invoice->id);
        $this->assertSame('synced', $link->status);
        $this->assertSame([], $link->details['differences']);
        $this->assertEquals(6040, $link->details['billing']['total']);
        $this->assertEquals(6040, $link->details['akaunting']['total']);
        $this->assertEquals(540, $link->details['akaunting']['tax']);
        $this->assertEquals(500, $link->details['akaunting']['discount']);

        // Repeats are no-ops; an edit updates the same document.
        $this->sync()->syncInvoice($invoice->fresh());
        $this->assertSame(0, $fake->count('PUT', '#^documents/\d+$#'));
        $invoice->public_notes = 'Thank you';
        $invoice->save();
        $this->assertSame($docId, $this->sync()->syncInvoice($invoice->fresh()));
        $this->assertSame('Thank you', $fake->documents[$docId]['notes']);

        // A create whose response was lost is found by order_number and adopted.
        $fake->documents[900] = ['id' => 900, 'type' => 'invoice', 'document_number' => $lost->number, 'order_number' => 'IN-INVOICE-' . $lost->hashed_id, 'amount' => 0, 'items' => []];
        $this->assertSame(900, $this->sync()->syncInvoice($lost));
        $this->assertCount(2, $fake->documents);
        $this->assertSame(0, $fake->count('POST', '#^documents$#') - 1);   // only the first invoice was POSTed

        // Same number used by an unrelated Akaunting invoice: never overwritten.
        $fake->documents[901] = ['id' => 901, 'type' => 'invoice', 'document_number' => $clash->number, 'order_number' => 'SOMEONE-ELSE', 'amount' => 10, 'items' => []];
        $this->assertThrows(fn () => $this->sync()->syncInvoice($clash), AkauntingException::class, 'did not come from this billing invoice');
        $this->assertSame('needs_review', $this->link('invoice', (string) $clash->id)->status);
        $this->assertEquals(10, $fake->documents[901]['amount']);
        $this->assertSame([], $fake->violations);
    }

    /** 6. A total that differs is recorded for review, and stops automatic sync until retried */
    public function test_reconciliation_mismatch_is_recorded_and_holds_the_invoice(): void
    {
        $client = $this->customer();
        $invoice = $this->issued($client);
        $fake = $this->enableAkaunting();
        $fake->amountSkew = 25.0;

        $this->assertThrows(fn () => $this->sync()->syncInvoice($invoice), AkauntingException::class, 'differ');

        $link = $this->link('invoice', (string) $invoice->id);
        $this->assertSame('mismatch', $link->status);
        $this->assertNotNull($link->remote_id);                       // the API call succeeded
        $this->assertTrue(collect($link->details['differences'])->contains(fn ($d) => str_starts_with($d, 'total:')));
        $this->assertNull($link->synced_at);

        // Automatic syncs leave it alone.
        $puts = $fake->count('PUT', '#^documents/#');
        IntegrationHub::emit($this->company, 'invoice.updated', [], $invoice, ['akaunting']);
        $this->assertSame('failed', $this->lastRow('Invoice', $invoice->id)->status);
        $this->assertSame($puts, $fake->count('PUT', '#^documents/#'));
        $this->assertSame('mismatch', $link->fresh()->status);

        // Fixed in Akaunting, retried manually: reconciled.
        $fake->amountSkew = 0.0;
        $this->assertSame($link->remote_id, $this->sync()->syncInvoice($invoice->fresh(), true));
        $this->assertSame('synced', $link->fresh()->status);
        $this->assertCount(1, $fake->documents);
    }

    /** 12. Missing item / tax / payment-method mappings stop the sync with a configuration error */
    public function test_missing_mappings_stop_the_sync_with_a_clear_error(): void
    {
        $client = $this->customer();
        $unmappedItem = $this->issued($client, 'RAM-16GB');
        $fake = $this->enableAkaunting();

        $this->assertThrows(fn () => $this->sync()->syncInvoice($unmappedItem), AkauntingException::class, "no Akaunting item mapped for product 'RAM-16GB'");
        $this->assertSame('failed', $this->link('invoice', (string) $unmappedItem->id)->status);

        config(['pcfix.akaunting.default_item_id' => '20', 'pcfix.akaunting.tax_map' => '']);
        $this->assertThrows(fn () => $this->sync()->syncInvoice($unmappedItem->fresh()), AkauntingException::class, "no Akaunting tax mapped for billing tax 'vat@12'");
        $this->assertSame(0, $fake->count('POST', '#^documents$#'));

        config(['pcfix.akaunting.tax_map' => 'VAT@12=7', 'pcfix.akaunting.methods.maya' => ['account_id' => null, 'payment_method' => null]]);
        $docId = $this->sync()->syncInvoice($unmappedItem->fresh());
        $this->assertSame(20, $fake->documents[$docId]['items'][1]['item_id']);   // default item for unmapped products

        $payment = $this->pay($unmappedItem, 500, 'maya');
        $this->assertSame('failed', $this->link('transaction', $this->txKey($payment, $unmappedItem))->status);
        $this->assertStringContainsString('AKAUNTING_ACCOUNT_MAYA_ID', $this->link('transaction', $this->txKey($payment, $unmappedItem))->last_error);
        $this->assertSame([], $fake->transactions);
    }

    /* ------------------------------------------------------------------ */
    /* Payments (7, 8, 9, 10, 11)                                          */
    /* ------------------------------------------------------------------ */

    /** 7, 10. Payments synced with deterministic number/reference, partial then full, balance verified */
    public function test_partial_then_full_payments_are_synced_and_balances_verified(): void
    {
        $fake = $this->enableAkaunting();
        $invoice = $this->issued($this->customer());

        $gcash = $this->pay($invoice, 1000, 'gcash', 'GC-778899');
        $docId = $this->link('invoice', (string) $invoice->id)->remote_id;
        $this->assertNotNull($docId, 'the payment synced its invoice first');

        $key = $this->txKey($gcash, $invoice);
        $link = $this->link('transaction', $key);
        $tx = $fake->transactions[$link->remote_id];

        $this->assertSame('synced', $link->status);
        $this->assertSame('IN-PAY-' . $gcash->hashed_id . '-' . $invoice->hashed_id, $tx['number']);
        $this->assertSame('IN-PAYMENT-' . $gcash->hashed_id, $tx['reference']);
        $this->assertSame('income', $tx['type']);
        $this->assertSame(3, $tx['account_id']);
        $this->assertSame('offline-payments.gcash.3', $tx['payment_method']);
        $this->assertEquals(1000, $tx['amount']);
        $this->assertSame($docId, $tx['document_id']);
        $this->assertStringContainsString(Receipt::query()->where('payment_id', $gcash->id)->value('receipt_number'), $tx['description']);
        $this->assertStringContainsString('GC-778899', $tx['description']);
        $this->assertEquals(5040, $link->details['akaunting_balance']);   // partial payment
        $this->assertSame('partial', $link->details['akaunting_status']);
        $this->assertSame([], $link->details['differences']);

        // GCash and Maya share an Invoice Ninja payment type but stay distinct.
        $maya = $this->pay($invoice, 5040, 'maya');
        $this->assertSame((int) $gcash->type_id, (int) $maya->type_id);
        $mayaLink = $this->link('transaction', $this->txKey($maya, $invoice));
        $this->assertSame(4, $fake->transactions[$mayaLink->remote_id]['account_id']);
        $this->assertSame('maya', BillingPayloads::payment($maya)['method']);
        $this->assertEquals(0, $mayaLink->details['akaunting_balance']);
        $this->assertSame('paid', $mayaLink->details['akaunting_status']);
        $this->assertSame([], $mayaLink->details['differences']);     // includes billing balance == Akaunting balance
        $this->assertCount(2, $fake->transactions);
    }

    /** 8. Duplicate payments prevented: repeats, lost responses and 422 duplicate numbers */
    public function test_duplicate_payments_are_prevented(): void
    {
        $fake = $this->enableAkaunting();
        $invoice = $this->issued($this->customer());
        $payment = $this->pay($invoice, 1000, 'cash');
        $this->assertCount(1, $fake->transactions);

        // payment.received + receipt.issued + a repeated sync: still one transaction.
        $this->sync()->syncPayment($payment);
        $this->pay($invoice, 1000, 'cash', $payment->transaction_reference);   // same reference: billing returns the existing payment
        $this->assertCount(1, $fake->transactions);
        $this->assertSame(1, $fake->count('POST', '#^documents/\d+/transactions$#'));

        // The create succeeded but the response was lost: found by number and adopted.
        $second = $this->pay($invoice, 500, 'bank_transfer');
        $link = $this->link('transaction', $this->txKey($second, $invoice));
        $txId = $link->remote_id;
        $link->forceFill(['remote_id' => null, 'status' => 'failed', 'fingerprint' => null])->save();
        $this->sync()->syncPayment($second);
        $this->assertSame($txId, $link->fresh()->remote_id);
        $this->assertCount(2, $fake->transactions);

        // Akaunting reports the number as taken by an unknown transaction: review, nothing posted twice.
        $third = $this->pay($this->issued($this->customer()), 200, 'cash');
        $thirdLink = $this->link('transaction', $this->txKey($third, $third->invoices->first()));
        $before = count($fake->transactions);
        $thirdLink->forceFill(['remote_id' => null, 'status' => 'failed', 'fingerprint' => null])->save();
        $orphan = $fake->transactions[array_key_last($fake->transactions)];
        unset($fake->transactions[array_key_last($fake->transactions)]);
        $fake->transactions[777] = array_merge($orphan, ['id' => 777, 'document_id' => 1]);  // same number, other document
        $this->assertThrows(fn () => $this->sync()->syncPayment($third), AkauntingException::class, 'used by another invoice');
        $this->assertSame('needs_review', $thirdLink->fresh()->status);
        $this->assertCount($before, $fake->transactions);
    }

    /** 9. Payments are processed one at a time per company */
    public function test_payments_are_processed_sequentially(): void
    {
        $fake = $this->enableAkaunting();
        $invoice = $this->issued($this->customer());
        $this->sync()->syncInvoice($invoice);

        // Another worker is syncing a payment: this one waits, then retries later with back-off.
        $lock = Cache::lock(AkauntingSync::paymentLockKey($this->company->id), 30);
        $this->assertTrue($lock->get());
        $payment = $this->pay($invoice, 700, 'cash');
        $row = $this->lastRow('Payment', $payment->id);
        $this->assertSame('pending', $row->status);
        $this->assertTrue($row->next_attempt_at->isFuture());
        $this->assertSame([], $fake->transactions);

        $lock->release();
        $this->travel(2)->minutes();
        IntegrationHub::deliverDue();
        $this->assertSame('delivered', $row->fresh()->status);
        $this->assertCount(1, $fake->transactions);
    }

    /** 11. Overpayment detected before posting; automatic sync stops until reviewed */
    public function test_overpayment_is_flagged_and_not_sent(): void
    {
        $fake = $this->enableAkaunting();
        $invoice = $this->issued($this->customer());
        $docId = $this->sync()->syncInvoice($invoice);

        // Someone recorded 5,500 directly in Akaunting: only 540 is left there.
        $fake->transactions[600] = ['id' => 600, 'type' => 'income', 'number' => 'TRA-0001', 'document_id' => $docId, 'amount' => 5500, 'account_id' => 1];

        $payment = $this->pay($invoice, 2000, 'cash');
        $link = $this->link('transaction', $this->txKey($payment, $invoice));

        $this->assertSame('needs_review', $link->status);
        $this->assertStringContainsString('Overpayment', $link->last_error);
        $this->assertEquals(540, $link->details['akaunting_remaining']);
        $this->assertSame(0, $fake->count('POST', '#^documents/\d+/transactions$#'));

        $this->assertThrows(fn () => $this->sync()->syncPayment($payment), AkauntingException::class, 'awaits manual review');
        $this->assertSame(0, $fake->count('POST', '#^documents/\d+/transactions$#'));
    }

    /* ------------------------------------------------------------------ */
    /* Transport errors (13, 14, 15, 16)                                   */
    /* ------------------------------------------------------------------ */

    /** 13. Network timeout: retried with back-off, no duplicate afterwards */
    public function test_network_timeout_is_retried_with_backoff(): void
    {
        $fake = $this->enableAkaunting();
        $client = $this->customer();
        $fake->failNext('POST', '#^contacts$#', 'timeout');

        IntegrationHub::emit($this->company, 'customer.updated', [], $client, ['akaunting']);
        $row = $this->lastRow('Client', $client->id);

        $this->assertSame('pending', $row->status);
        $this->assertSame(1, (int) $row->attempts);
        $this->assertStringContainsString('timed out', $row->last_error);
        $this->assertTrue($row->next_attempt_at->isFuture());
        $this->assertSame('failed', $this->link('contact', (string) $client->id)->status);

        IntegrationHub::deliverDue();                 // not due yet
        $this->assertSame(1, (int) $row->fresh()->attempts);

        $this->travel(2)->minutes();
        IntegrationHub::deliverDue();
        $this->assertSame('delivered', $row->fresh()->status);
        $this->assertCount(1, $fake->contacts);

        // Bounded: after AKAUNTING_RETRY_ATTEMPTS the event fails for good.
        config(['pcfix.akaunting.retry_attempts' => 2]);
        $other = $this->customer();
        $fake->failNext('POST', '#^contacts$#', 'timeout');
        $fake->failNext('POST', '#^contacts$#', 'timeout');
        IntegrationHub::emit($this->company, 'customer.updated', [], $other, ['akaunting']);
        $this->travel(10)->minutes();
        IntegrationHub::deliverDue();
        $this->assertSame('failed', $this->lastRow('Client', $other->id)->status);
    }

    /** 14. HTTP 401 / 403: not retried automatically, clear cause */
    public function test_401_and_403_fail_without_automatic_retry(): void
    {
        $fake = $this->enableAkaunting();
        [$a, $b] = [$this->customer(), $this->customer()];

        $fake->failNext('GET', '#^contacts$#', 401, ['message' => 'Invalid credentials.', 'status_code' => 401]);
        IntegrationHub::emit($this->company, 'customer.updated', [], $a, ['akaunting']);
        $row = $this->lastRow('Client', $a->id);
        $this->assertSame('failed', $row->status);
        $this->assertNull($row->next_attempt_at);
        $this->assertSame(401, (int) $row->response_code);
        $this->assertStringContainsString('AKAUNTING_USERNAME', $row->last_error);
        $this->assertStringNotContainsString('test-only-secret', $row->last_error);

        $fake->failNext('GET', '#^contacts$#', 403, ['message' => 'This action is unauthorized.', 'status_code' => 403]);
        IntegrationHub::emit($this->company, 'customer.updated', [], $b, ['akaunting']);
        $row = $this->lastRow('Client', $b->id);
        $this->assertSame('failed', $row->status);
        $this->assertStringContainsString('permission', $row->last_error);

        // Manual retry once the cause is fixed.
        $this->assertTrue(IntegrationHub::retry($row));
        $this->assertSame('synced', $this->link('contact', (string) $b->id)->status);
    }

    /** 15. HTTP 422: permanent, field errors recorded */
    public function test_422_validation_error_is_recorded_with_field_details(): void
    {
        $invoice = $this->issued($this->customer());
        $fake = $this->enableAkaunting();
        $this->sync()->syncClient($invoice->client);
        $fake->failNext('POST', '#^documents$#', 422, ['message' => 'The given data was invalid.', 'errors' => ['due_at' => ['The due at must be a date after or equal to issued at.']], 'status_code' => 422]);

        IntegrationHub::emit($this->company, 'invoice.created', [], $invoice, ['akaunting']);
        $row = $this->lastRow('Invoice', $invoice->id);

        $this->assertSame('failed', $row->status);
        $this->assertSame(422, (int) $row->response_code);
        $this->assertNull($row->next_attempt_at);
        $this->assertStringContainsString('due_at: The due at must be', $this->link('invoice', (string) $invoice->id)->last_error);
        $this->assertSame([], $fake->documents);
    }

    /** 16. HTTP 500: retried (transient), except "No query results" lookups */
    public function test_500_server_error_is_retried(): void
    {
        $invoice = $this->issued($this->customer());
        $fake = $this->enableAkaunting();
        $this->sync()->syncClient($invoice->client);
        $fake->failNext('POST', '#^documents$#', 500, ['message' => 'Server Error', 'status_code' => 500]);

        IntegrationHub::emit($this->company, 'invoice.created', [], $invoice, ['akaunting']);
        $row = $this->lastRow('Invoice', $invoice->id);
        $this->assertSame('pending', $row->status);
        $this->assertSame(500, (int) $row->response_code);

        $this->travel(2)->minutes();
        IntegrationHub::deliverDue();
        $this->assertSame('delivered', $row->fresh()->status);
        $this->assertCount(1, $fake->documents);

        $notFound = new AkauntingException('GET /api/documents/X -> HTTP 500: No query results for model', false, 500);
        $this->assertTrue($notFound->isNotFound());
    }

    /* ------------------------------------------------------------------ */
    /* Unsupported operations (20)                                         */
    /* ------------------------------------------------------------------ */

    /** 20. Refunds, voids, deletions and credit notes are flagged for review, never applied */
    public function test_refunds_voids_deletions_and_credit_notes_are_flagged_not_synced(): void
    {
        $fake = $this->enableAkaunting();
        $invoice = $this->issued($this->customer());
        $payment = $this->pay($invoice, 2000, 'cash');
        $link = $this->link('transaction', $this->txKey($payment, $invoice));
        $txId = $link->remote_id;
        $vars = Ninja::eventVars($this->user->id);

        // Partial refund in billing.
        $payment->invoices()->updateExistingPivot($invoice->id, ['refunded' => 500]);
        $payment->refunded = 500;
        $payment->status_id = Payment::STATUS_PARTIALLY_REFUNDED;
        $payment->save();
        IntegrationHub::emit($this->company, 'payment.refunded', [], $payment, ['akaunting']);   // as AkauntingSyncListener does on PaymentWasRefunded

        $this->assertSame('needs_review', $link->fresh()->status);
        $this->assertStringContainsString('Refunds are not supported', $link->fresh()->last_error);
        $this->assertEquals(2000, $fake->transactions[$txId]['amount']);       // untouched

        // Deleted invoice: Akaunting document kept (deleting it would also delete its payments).
        $docId = $this->link('invoice', (string) $invoice->id)->remote_id;
        $invoice->is_deleted = true;
        $invoice->save();
        event(new \App\Events\Invoice\InvoiceWasDeleted($invoice, $this->company, $vars));
        $this->assertSame('needs_review', $this->link('invoice', (string) $invoice->id)->status);
        $this->assertArrayHasKey($docId, $fake->documents);

        // Voided payment on another invoice.
        $other = $this->issued($this->customer());
        $p2 = $this->pay($other, 300, 'cash');
        $p2->status_id = Payment::STATUS_CANCELLED;
        $p2->save();
        // (Invoice Ninja's own PaymentVoidedActivity listener cannot handle a dispatched event in tests.)
        IntegrationHub::emit($this->company, 'payment.voided', [], $p2, ['akaunting']);
        $this->assertSame('needs_review', $this->link('transaction', $this->txKey($p2, $other))->status);

        // Credit note.
        $credit = Credit::factory()->create(['company_id' => $this->company->id, 'user_id' => $this->user->id, 'client_id' => $other->client_id, 'status_id' => Credit::STATUS_SENT, 'amount' => 300, 'number' => 'CN-' . random_int(1000, 9999)]);
        event(new \App\Events\Credit\CreditWasCreated($credit, $this->company, $vars));
        $flag = $this->link('credit', (string) $credit->id);
        $this->assertSame('needs_review', $flag->status);
        $this->assertStringContainsString('Credit notes are not synced', $flag->last_error);

        $this->assertSame([], $fake->violations);   // no DELETE, no missing scope
    }

    /* ------------------------------------------------------------------ */
    /* Backfill and monitoring                                             */
    /* ------------------------------------------------------------------ */

    public function test_backfill_dry_run_then_sync_is_repeatable(): void
    {
        $client = $this->customer();
        $sent = $this->issued($client);
        $draft = $this->taxedInvoice($client);
        $payment = $this->pay($sent, 1000, 'bank_transfer');   // recorded before the integration was enabled
        $fake = $this->enableAkaunting(['default_item_id' => '20']);   // the account's other invoices have lines without product keys

        $this->withoutMockingConsoleOutput();
        $code = \Illuminate\Support\Facades\Artisan::call('pcfix:akaunting', ['action' => 'backfill', '--company' => $this->company->id, '--dry-run' => true]);
        $this->assertSame(0, $code, \Illuminate\Support\Facades\Artisan::output());
        $this->assertSame(0, count(Http::recorded()), 'a dry run must not call Akaunting');

        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('pcfix:akaunting', ['action' => 'backfill', '--company' => $this->company->id, '--chunk' => 2]), \Illuminate\Support\Facades\Artisan::output());

        $this->assertSame('synced', $this->link('contact', (string) $client->id)->status);
        $this->assertSame('synced', $this->link('invoice', (string) $sent->id)->status);
        $this->assertNull($this->link('invoice', (string) $draft->id));
        $this->assertSame('synced', $this->link('transaction', $this->txKey($payment, $sent))->status);
        $posts = $fake->count('POST', '#.*#');
        $puts = $fake->count('PUT', '#.*#');

        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('pcfix:akaunting', ['action' => 'backfill', '--company' => $this->company->id]), \Illuminate\Support\Facades\Artisan::output());
        $this->assertSame([$posts, $puts], [$fake->count('POST', '#.*#'), $fake->count('PUT', '#.*#')]);
        $this->assertSame([], $fake->violations);
    }

    public function test_check_command_verifies_connection_and_mappings_before_enabling(): void
    {
        $fake = $this->enableAkaunting(['enabled' => false]);
        $this->withoutMockingConsoleOutput();

        $code = \Illuminate\Support\Facades\Artisan::call('pcfix:akaunting', ['action' => 'check']);
        $out = \Illuminate\Support\Facades\Artisan::output();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('sync: disabled', $out);
        $this->assertStringContainsString('Authenticated', $out);
        $this->assertStringContainsString('income category #3 = Repair services', $out);
        $this->assertStringContainsString('tax #7 = VAT (12', $out);
        $this->assertStringNotContainsString('test-only-secret', $out);

        // An id that does not exist in Akaunting is reported, and nothing is written.
        unset($fake->lookups['items'][22]);
        $this->assertSame(1, \Illuminate\Support\Facades\Artisan::call('pcfix:akaunting', ['action' => 'check']));
        $this->assertStringContainsString('item #22 not found', \Illuminate\Support\Facades\Artisan::output());
        $this->assertSame(0, $fake->count('POST', '#.*#') + $fake->count('PUT', '#.*#'));
    }

    public function test_sync_page_shows_status_review_queue_and_respects_roles(): void
    {
        $client = $this->customer();
        $invoice = $this->issued($client);
        $fake = $this->enableAkaunting();
        $fake->amountSkew = 3.0;

        try {
            $this->sync()->syncInvoice($invoice);
        } catch (AkauntingException) {
        }

        $link = $this->link('invoice', (string) $invoice->id);
        $this->assertSame('mismatch', $link->status);

        $this->console($this->user)->get(route('ops.akaunting.index'))->assertOk()
            ->assertSee('Akaunting sync')->assertSee('Last successful sync')->assertSee($client->present()->name())
            ->assertSee('Invoice ' . $invoice->number)->assertSee('Mismatch')->assertSee('total: billing')
            ->assertSee('akaunting.pcfix.test')->assertDontSee('test-only-secret')->assertDontSee('api@pcfix.test');
        $this->console($this->user)->get(route('ops.akaunting.index', ['status' => 'attention', 'entity' => 'invoice']))->assertOk()->assertSee($invoice->number);
        $this->console($this->user)->get(route('ops.integrations.index'))->assertOk()->assertSee('Akaunting (REST API)');

        $fake->amountSkew = 0.0;
        $this->console($this->user)->post(route('ops.akaunting.retry', $link->hashed_id))->assertSessionHas('ops_success');
        $this->assertSame('synced', $link->fresh()->status);
        $this->console($this->user)->post(route('ops.akaunting.check'))->assertSessionHas('ops_success');

        $fake->amountSkew = 1.0;
        $invoice->public_notes = 'changed';
        $invoice->save();
        try {
            $this->sync()->syncInvoice($invoice->fresh());
        } catch (AkauntingException) {
        }
        $this->console($this->user)->post(route('ops.akaunting.reviewed', $link->hashed_id))->assertSessionHas('ops_success');
        $this->assertSame('reviewed', $link->fresh()->status);

        $this->console($this->makeStaff('cashier'))->get(route('ops.akaunting.index'))->assertForbidden();
        $management = $this->makeStaff('management');
        $this->console($management)->get(route('ops.akaunting.index'))->assertOk();
        $this->console($management)->post(route('ops.akaunting.retry', $link->hashed_id))->assertForbidden();
    }

    public function test_payment_method_resolution_never_guesses_mobile_wallets(): void
    {
        $this->assertSame('cash', PaymentMethods::fromType(PaymentType::CASH));
        $this->assertSame('check', PaymentMethods::fromType(PaymentType::CHECK));
        $this->assertSame('card', PaymentMethods::fromType(PaymentType::VISA));
        $this->assertSame('bank_transfer', PaymentMethods::fromType(PaymentType::BANK_TRANSFER));
        $this->assertNull(PaymentMethods::fromType(PaymentType::MOBILE_PAYMENT));

        $this->enableAkaunting();
        $invoice = $this->issued($this->customer());
        $payment = Payment::factory()->create([
            'company_id' => $this->company->id, 'user_id' => $this->user->id, 'client_id' => $invoice->client_id,
            'amount' => 100, 'type_id' => PaymentType::MOBILE_PAYMENT, 'status_id' => Payment::STATUS_COMPLETED, 'private_notes' => '',
        ]);
        $payment->invoices()->attach($invoice->id, ['amount' => 100]);
        $invoice->forceFill(['balance' => $invoice->balance - 100, 'paid_to_date' => 100, 'status_id' => Invoice::STATUS_PARTIAL])->save();

        $this->assertThrows(fn () => $this->sync()->syncPayment($payment), AkauntingException::class, 'GCash and Maya');

        $payment->private_notes = 'Maya paid at counter';   // label written by the billing console before receipts kept the method
        $payment->save();
        $this->assertNotNull(collect($this->sync()->syncPayment($payment->fresh(), true))->first());
        $this->assertSame('IN-PAYMENT-' . $payment->hashed_id, AkauntingPayloads::paymentRef($payment));
    }
}
