<?php

namespace Tests\Feature\PCFix;

use App\Factory\PaymentFactory;
use App\Jobs\Entity\EmailEntity;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Ops\IntegrationEvent;
use App\Models\Ops\OpsNotification;
use App\Models\Ops\Receipt;
use App\Repositories\PaymentRepository;
use App\Services\Ops\BillingMetrics;
use App\Services\Ops\ReminderService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Session;
use Tests\MockAccountData;
use Tests\TestCase;

/**
 * TO-BE process 3: payment recording / synchronization, automatic official
 * receipts, multi-channel reminders and receivables monitoring.
 */
class PaymentsReceiptsTest extends TestCase
{
    use DatabaseTransactions;
    use MockAccountData;
    use PCFixTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        Session::start();
        Model::reguard();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->makeTestData();
    }

    public function test_api_payments_are_idempotent_and_issue_sequential_official_receipts(): void
    {
        $job = $this->invoicedJob(3000);
        $invoice = $job->invoice;
        $year = now()->year;
        $next = Receipt::where('company_id', $this->company->id)->count() + 1;
        $or = fn (int $n) => sprintf('OR-%d-%05d', $year, $n);

        $this->api()->postJson('/api/v1/pcfix/payments', ['invoice_id' => $invoice->hashed_id, 'amount' => 1000, 'method' => 'gcash'])
            ->assertStatus(422)->assertJsonValidationErrors('transaction_reference');
        $this->api()->postJson('/api/v1/pcfix/payments', ['invoice_id' => $invoice->hashed_id, 'amount' => 5000, 'method' => 'cash'])
            ->assertStatus(422)->assertJsonValidationErrors('amount');

        $first = $this->api()->postJson('/api/v1/pcfix/payments', ['invoice_id' => $invoice->hashed_id, 'amount' => 1000, 'method' => 'gcash', 'transaction_reference' => 'GC-778899'])
            ->assertCreated()->assertJsonPath('duplicate', false)->assertJsonPath('data.receipt_number', $or($next))
            ->assertJsonPath('data.invoices.0.status', 'partially_paid');

        // Same GCash reference sent again (retry / double click) -> no second payment.
        $this->api()->postJson('/api/v1/pcfix/payments', ['invoice_id' => $invoice->hashed_id, 'amount' => 1000, 'method' => 'gcash', 'transaction_reference' => 'GC-778899'])
            ->assertOk()->assertJsonPath('duplicate', true)->assertJsonPath('data.id', $first->json('data.id'));
        $this->assertSame(1, Payment::where('transaction_reference', 'GC-778899')->where('company_id', $this->company->id)->count());

        $this->assertSame(Invoice::STATUS_PARTIAL, (int) $invoice->fresh()->status_id);
        $this->assertSame('invoiced', $job->fresh()->status);

        $this->api()->postJson('/api/v1/pcfix/payments', ['invoice_id' => $invoice->hashed_id, 'amount' => 2000, 'method' => 'cash', 'email_receipt' => false])
            ->assertCreated()->assertJsonPath('data.receipt_number', $or($next + 1))->assertJsonPath('data.invoices.0.status', 'paid');

        $invoice->refresh();
        $this->assertSame(Invoice::STATUS_PAID, (int) $invoice->status_id);
        $this->assertEquals(0.0, (float) $invoice->balance);
        $this->assertSame('paid', $job->fresh()->status);
        $this->assertNotNull($job->fresh()->paid_at);

        $receipts = Receipt::where('company_id', $this->company->id)->whereIn('payment_id', Payment::where('client_id', $invoice->client_id)->pluck('id'))->orderBy('id')->get();
        $this->assertCount(2, $receipts);
        $this->assertNotNull($receipts[0]->emailed_at, 'receipt emailed by default');
        $this->assertSame('none', $receipts[1]->email_channel, 'email_receipt=false respected');

        $events = IntegrationEvent::where('company_id', $this->company->id);
        $this->assertSame(2, (clone $events)->where('event', 'payment.received')->where('target', 'none')->count());
        $this->assertSame(1, (clone $events)->where('event', 'invoice.paid')->count());
        $this->assertSame(2, (clone $events)->where('event', 'receipt.issued')->count());

        // Invoice already paid -> not open for payment.
        $this->api()->postJson('/api/v1/pcfix/payments', ['invoice_id' => $invoice->hashed_id, 'amount' => 1, 'method' => 'cash'])->assertStatus(422);

        $this->api()->getJson('/api/v1/pcfix/receipts?client_id=' . $job->client->hashed_id)->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_payments_from_invoice_ninja_itself_get_exactly_one_receipt(): void
    {
        $job = $this->invoicedJob(800);
        $invoice = $job->invoice;
        $this->actAs($this->user);

        // As the admin app / client portal would record it (fires PaymentWasCreated).
        $payment = app(PaymentRepository::class)->save([
            'client_id' => $invoice->client_id,
            'amount' => 800,
            'date' => now()->toDateString(),
            'type_id' => '2',
            'invoices' => [['invoice_id' => $invoice->id, 'amount' => 800]],
        ], PaymentFactory::create($this->company->id, $this->user->id, $invoice->client_id));

        $receipt = Receipt::where('payment_id', $payment->id)->first();
        $this->assertNotNull($receipt, 'issued automatically by the PaymentWasCreated listener');
        $this->assertSame(800.0, $receipt->amount);
        $this->assertNotNull($receipt->emailed_at, 'native receipt or billing fallback email');
        $this->assertSame('paid', $job->fresh()->status);

        // Re-delivered event -> still one receipt.
        event(new \App\Events\Payment\PaymentWasCreated($payment, $this->company, \App\Utils\Ninja::eventVars()));
        $this->assertSame(1, Receipt::where('payment_id', $payment->id)->count());

        $this->console($this->user)->get(route('ops.receipts.show', $receipt->hashed_id))->assertOk()->assertSee($receipt->receipt_number)->assertSee('OFFICIAL RECEIPT');
        $this->actingAs($invoice->client->contacts()->first(), 'contact')->get(route('client.ops.receipts.show', $receipt->hashed_id))->assertOk()->assertSee($receipt->receipt_number);
    }

    public function test_console_records_payment_and_sends_multichannel_reminders(): void
    {
        config([
            'pcfix.sms.from' => '+15005550006', 'pcfix.sms.account_sid' => 'ACtest', 'pcfix.sms.auth_token' => 'secret',
            'pcfix.messenger.page_token' => 'page-token', 'pcfix.reminders.channels' => ['sms', 'messenger'],
        ]);
        Http::fake(['api.twilio.com/*' => Http::response(['sid' => 'SM1'], 201), 'graph.facebook.com/*' => Http::response(['message_id' => 'm1'], 200)]);
        Bus::fake([EmailEntity::class]);

        $client = $this->customer(['phone' => '0917 123 4567', 'custom_value4' => '24680135792468']);
        $job = $this->invoicedJob(1200, $client);
        $invoice = $job->invoice;
        $invoice->forceFill(['due_date' => now()->subDays(10)->toDateString()])->saveQuietly();

        // Daily automation: overdue -> SMS + Messenger once per interval.
        $r = app(ReminderService::class)->runDaily($this->company);
        $this->assertGreaterThanOrEqual(1, $r['overdue']);
        Http::assertSent(fn ($req) => str_contains($req->url(), 'api.twilio.com') && $req['To'] === '+639171234567' && str_contains($req['Body'], $invoice->number));
        Http::assertSent(fn ($req) => str_contains($req->url(), 'graph.facebook.com') && $req['recipient']['id'] === '24680135792468');

        $sent = count(Http::recorded());
        app(ReminderService::class)->runDaily($this->company);
        $this->assertSame($sent, count(Http::recorded()), 'second run in the same interval sends nothing');
        $this->assertSame(1, OpsNotification::where('channel', 'sms')->where('recipient_id', $client->contacts->first()->id)->where('delivery_status', 'sent')->count());

        // Manual reminder from the console on all three channels.
        $this->console($this->user)->post(route('ops.billing.remind', $invoice->hashed_id), ['channels' => ['email', 'sms', 'messenger']])
            ->assertSessionHas('ops_success', fn ($m) => str_contains($m, 'Email: sent') && str_contains($m, 'Sms: sent') && str_contains($m, 'Messenger: sent'));
        Bus::assertDispatched(EmailEntity::class);

        // Record a counter payment; official receipt is issued.
        $this->console($this->user)->post(route('ops.billing.payment', $invoice->hashed_id), ['amount' => 1200, 'method' => 'cash', 'email_receipt' => '1'])
            ->assertSessionHasNoErrors()->assertSessionHas('ops_success', fn ($m) => str_contains($m, 'Official receipt OR-'));
        $this->assertSame(Invoice::STATUS_PAID, (int) $invoice->fresh()->status_id);
        $this->console($this->user)->get(route('ops.billing.index', ['bucket' => 'paid']))->assertOk()->assertSee($invoice->number);
    }

    public function test_receivables_aging_and_monitoring_api(): void
    {
        $metrics = fn () => BillingMetrics::forRange($this->company);
        $before = $metrics()->aging();

        $make = function (float $amount, int $daysOverdue) {
            $job = $this->invoicedJob($amount);
            $job->invoice->forceFill(['due_date' => now()->subDays($daysOverdue)->toDateString()])->saveQuietly();

            return $job->invoice;
        };

        $make(100, -5);   // not due yet
        $make(200, 10);   // 1-30
        $make(300, 45);   // 31-60
        $make(400, 75);   // 61-90
        $make(500, 120);  // 90+

        $after = $metrics()->aging();
        foreach (['current' => 100, 'd1_30' => 200, 'd31_60' => 300, 'd61_90' => 400, 'd90_plus' => 500] as $bucket => $amount) {
            $this->assertEqualsWithDelta($amount, $after[$bucket]['amount'] - $before[$bucket]['amount'], 0.001, $bucket);
            $this->assertSame(1, $after[$bucket]['count'] - $before[$bucket]['count'], $bucket);
        }

        $res = $this->api()->getJson('/api/v1/pcfix/receivables')->assertOk()->assertJsonStructure(['data' => ['currency', 'kpis' => ['collected', 'invoiced', 'outstanding', 'overdue', 'quotes_awaiting'], 'aging', 'top_balances']]);
        $this->assertEqualsWithDelta($after['d90_plus']['amount'], $res->json('data.aging.d90_plus.amount'), 0.001);

        $client = Invoice::where('company_id', $this->company->id)->latest('id')->first()->client;
        $account = $this->api()->getJson('/api/v1/pcfix/customers/' . $client->hashed_id . '/account')->assertOk()->assertJsonCount(1, 'data.open_invoices');
        $this->assertEqualsWithDelta(500, $account->json('data.aging.d90_plus.amount'), 0.001);
    }
}
