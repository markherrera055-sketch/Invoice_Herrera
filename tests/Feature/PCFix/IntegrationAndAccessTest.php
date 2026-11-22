<?php

namespace Tests\Feature\PCFix;

use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Company;
use App\Models\Ops\BillingJob;
use App\Models\Ops\IntegrationEvent;
use App\Models\Ops\OpsAuditLog;
use App\Models\Ops\Receipt;
use App\Services\Ops\CustomerMatcher;
use App\Services\Ops\IntegrationHub;
use App\Services\Ops\PaymentRecorder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Session;
use Tests\MockAccountData;
use Tests\TestCase;

/**
 * Integration with the other PCFix systems (signed webhooks with retry),
 * console pages, role-based access (console + API), IDOR and portal scoping.
 */
class IntegrationAndAccessTest extends TestCase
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

    public function test_events_are_delivered_signed_to_subscribed_systems_and_retried(): void
    {
        config([
            'pcfix.integrations.secret' => 'shared-secret',
            'pcfix.integrations.targets.service.url' => 'https://service.pcfix.test/hooks/billing',
            'pcfix.integrations.targets.accounting.url' => 'https://akaunting.pcfix.test/hooks/billing',
            'pcfix.integrations.targets.sales.url' => null,
        ]);

        Http::fake([
            'service.pcfix.test/*' => Http::sequence()->push('down', 503)->push(['ok' => true], 200),
            'akaunting.pcfix.test/*' => Http::response(['ok' => true], 200),
        ]);

        $this->actAs($this->user);
        $result = app(CustomerMatcher::class)->resolve($this->company, $this->user->id, ['customer_name' => 'Webhook Customer', 'email' => 'hook.customer@example.com']);
        $this->assertSame('created', $result['status']);

        // customer.* goes to accounting (and sales, not configured) but not to the service system.
        $rows = IntegrationEvent::where('company_id', $this->company->id)->where('event', 'customer.created')->get();
        $this->assertSame(['accounting'], $rows->pluck('target')->all());
        $this->assertSame('delivered', $rows[0]->status);

        Http::assertSent(function ($req) {
            return str_contains($req->url(), 'akaunting.pcfix.test')
                && $req->hasHeader('X-PCFix-Event', 'customer.created')
                && $req->header('X-PCFix-Signature')[0] === 'sha256=' . hash_hmac('sha256', $req->body(), 'shared-secret')
                && json_decode($req->body(), true)['data']['client']['name'] === 'Webhook Customer';
        });

        // quote.sent goes to the service system: first attempt fails (503) and is scheduled for retry.
        $job = $this->openJob($result['client']);
        $this->quoteFor($job, 900);

        $row = IntegrationEvent::where('company_id', $this->company->id)->where('event', 'quote.sent')->where('target', 'service')->firstOrFail();
        $this->assertSame('pending', $row->status);
        $this->assertSame(1, $row->attempts);
        $this->assertSame(503, $row->response_code);
        $this->assertTrue($row->next_attempt_at->isFuture());
        $this->assertFalse(IntegrationEvent::where('event', 'quote.sent')->where('target', 'accounting')->exists(), 'accounting does not subscribe to quote.*');

        // Not due yet -> nothing happens; after the back-off -> delivered.
        IntegrationHub::deliverDue();
        $this->assertSame(1, $row->fresh()->attempts);

        $this->travel(2)->minutes();
        $this->artisan('pcfix:integrations')->assertSuccessful();
        $row->refresh();
        $this->assertSame('delivered', $row->status);
        $this->assertSame(2, $row->attempts);

        $this->console($this->user)->get(route('ops.integrations.index'))->assertOk()->assertSee('quote.sent');
        $this->console($this->user)->get(route('ops.integrations.show', $row->hashed_id))->assertOk()->assertSee('service.pcfix.test');
    }

    public function test_failed_delivery_stops_after_max_attempts_and_can_be_retried_from_the_console(): void
    {
        config(['pcfix.integrations.targets.accounting.url' => 'https://akaunting.pcfix.test/hooks', 'pcfix.integrations.max_attempts' => 2]);
        Http::fake(['akaunting.pcfix.test/*' => Http::sequence()->push('err', 500)->push('err', 500)->push(['ok' => true], 200)]);

        $this->actAs($this->user);
        app(CustomerMatcher::class)->resolve($this->company, $this->user->id, ['customer_name' => 'Retry Customer', 'phone' => '0917 000 1122']);

        $row = IntegrationEvent::where('company_id', $this->company->id)->where('event', 'customer.created')->firstOrFail();
        $this->travel(2)->minutes();
        IntegrationHub::deliverDue();
        $this->assertSame('failed', $row->fresh()->status);

        $this->console($this->user)->post(route('ops.integrations.retry', $row->hashed_id))->assertSessionHas('ops_success');
        $this->assertSame('delivered', $row->fresh()->status);
        $this->assertTrue(OpsAuditLog::where('action', 'integration.retried')->exists());
    }

    public function test_every_console_page_renders_for_an_administrator(): void
    {
        $template = $this->template();
        $job = $this->invoicedJob(1500);
        $this->actAs($this->user);
        [$payment] = app(PaymentRecorder::class)->record($job->invoice, $this->user, ['amount' => 500, 'method' => 'cash']);
        $receipt = Receipt::where('payment_id', $payment->id)->firstOrFail();
        $pending = $this->openJob();
        $this->quoteFor($pending, 300);
        $event = IntegrationEvent::where('company_id', $this->company->id)->firstOrFail();

        $pages = [
            route('ops.dashboard'), route('ops.dashboard', ['from' => now()->subMonths(6)->toDateString()]), route('ops.notifications'),
            route('ops.customers.index'), route('ops.customers.index', ['view' => 'duplicates']), route('ops.customers.index', ['view' => 'balance']),
            route('ops.customers.create'), route('ops.customers.show', $job->client->hashed_id),
            route('ops.jobs.index'), route('ops.jobs.index', ['status' => 'awaiting_approval']), route('ops.jobs.create'),
            route('ops.jobs.show', $job->hashed_id), route('ops.jobs.show', $pending->hashed_id),
            route('ops.templates.index'), route('ops.templates.create'), route('ops.templates.edit', $template->hashed_id),
            route('ops.billing.index'), route('ops.billing.index', ['bucket' => 'overdue']), route('ops.billing.index', ['bucket' => 'partial']),
            route('ops.receipts.index'), route('ops.receipts.show', $receipt->hashed_id),
            route('ops.integrations.index'), route('ops.integrations.show', $event->hashed_id), route('ops.integrations.api'),
            route('ops.admin.users'), route('ops.admin.settings'), route('ops.admin.audit'),
        ];

        foreach ($pages as $url) {
            $response = $this->console($this->user)->get($url);
            $e = $response->exception;
            $this->assertSame(200, $response->status(), "GET {$url}" . ($e ? ' - ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() : ''));
        }

        // Template create / update through the form.
        $this->console($this->user)->post(route('ops.templates.store'), [
            'name' => 'OS reinstall', 'category' => 'Software', 'valid_days' => 10, 'is_active' => '1',
            'lines' => [['kind' => 'labor', 'description' => 'Windows reinstall', 'quantity' => 2, 'price' => 500], ['kind' => 'fee', 'description' => 'Backup', 'quantity' => 1, 'price' => 300]],
        ])->assertRedirect(route('ops.templates.index'));
        $created = \App\Models\Ops\QuoteTemplate::where('company_id', $this->company->id)->where('name', 'OS reinstall')->firstOrFail();
        $this->assertSame(1300.0, $created->total());
        $this->console($this->user)->put(route('ops.templates.update', $created->hashed_id), [
            'name' => 'OS reinstall', 'is_active' => '0', 'lines' => [['kind' => 'labor', 'description' => 'Windows reinstall', 'quantity' => 2, 'price' => 550]],
        ])->assertRedirect();
        $this->assertSame(1100.0, $created->fresh()->total());
        $this->assertFalse($created->fresh()->is_active);
    }

    public function test_billing_roles_are_enforced_in_the_console_and_the_api(): void
    {
        $cashier = $this->makeStaff('cashier');
        $desk = $this->makeStaff('service_desk');
        $management = $this->makeStaff('management');
        $noRole = $this->makeStaff('none');
        $job = $this->invoicedJob(900);
        $invoice = $job->invoice;

        // Cashier: payments yes; quotations, templates, admin no.
        $this->console($cashier)->get(route('ops.billing.index'))->assertOk();
        $this->console($cashier)->get(route('ops.templates.index'))->assertForbidden();
        $this->console($cashier)->get(route('ops.jobs.create'))->assertForbidden();
        $this->console($cashier)->get(route('ops.admin.users'))->assertForbidden();
        $this->api($cashier)->postJson('/api/v1/pcfix/jobs', ['client_id' => $job->client->hashed_id, 'external_system' => 'service', 'external_reference' => 'X1', 'title' => 'x'])->assertUnauthorized();
        $this->api($cashier)->postJson('/api/v1/pcfix/payments', ['invoice_id' => $invoice->hashed_id, 'amount' => 100, 'method' => 'cash'])->assertCreated();

        // Service desk: quotations yes; payments and invoicing no.
        $this->api($desk)->postJson('/api/v1/pcfix/jobs', ['client_id' => $job->client->hashed_id, 'external_system' => 'service', 'external_reference' => 'DESK-1', 'title' => 'x'])->assertCreated();
        $this->api($desk)->postJson('/api/v1/pcfix/payments', ['invoice_id' => $invoice->hashed_id, 'amount' => 100, 'method' => 'cash'])->assertUnauthorized();
        $this->api($desk)->postJson('/api/v1/pcfix/jobs/' . $job->hashed_id . '/complete', [])->assertUnauthorized();
        $this->console($desk)->post(route('ops.billing.payment', $invoice->hashed_id), ['amount' => 1, 'method' => 'cash'])->assertForbidden();

        // Management: read-only.
        $this->console($management)->get(route('ops.dashboard'))->assertOk();
        $this->console($management)->get(route('ops.admin.audit'))->assertOk();
        $this->console($management)->post(route('ops.billing.remind', $invoice->hashed_id), ['channels' => ['email']])->assertForbidden();
        $this->api($management)->getJson('/api/v1/pcfix/receivables')->assertOk();

        // No billing role -> no access at all.
        $this->console($noRole)->get(route('ops.dashboard'))->assertForbidden();
        $this->api($noRole)->getJson('/api/v1/pcfix/receivables')->assertUnauthorized();
        $this->withHeaders(['X-API-TOKEN' => 'invalid', 'X-Requested-With' => 'XMLHttpRequest'])->getJson('/api/v1/pcfix/receivables')->assertForbidden();
    }

    public function test_records_of_another_company_or_customer_are_not_reachable(): void
    {
        $other = Company::factory()->create(['account_id' => $this->account->id]);
        $otherClient = Client::factory()->create(['company_id' => $other->id, 'user_id' => $this->user->id]);
        $foreign = new BillingJob();
        $foreign->company_id = $other->id;
        $foreign->client_id = $otherClient->id;
        $foreign->job_number = 'BJ-X-1';
        $foreign->external_reference = 'FOREIGN-1';
        $foreign->title = 'x';
        $foreign->save();

        $this->console($this->user)->get(route('ops.jobs.show', $foreign->hashed_id))->assertNotFound();
        $this->console($this->user)->post(route('ops.jobs.cancel', $foreign->hashed_id), ['reason' => 'x'])->assertNotFound();
        $this->console($this->user)->get(route('ops.customers.show', $otherClient->hashed_id))->assertNotFound();
        $this->api()->getJson('/api/v1/pcfix/jobs/' . $foreign->hashed_id)->assertNotFound();
        $this->api()->postJson('/api/v1/pcfix/jobs', ['client_id' => $otherClient->hashed_id, 'external_system' => 'service', 'external_reference' => 'Y', 'title' => 'x'])->assertNotFound();

        // Portal: a customer only sees their own receipts.
        $job = $this->invoicedJob(400);
        $this->actAs($this->user);
        [$payment] = app(PaymentRecorder::class)->record($job->invoice, $this->user, ['amount' => 400, 'method' => 'cash']);
        $receipt = Receipt::where('payment_id', $payment->id)->firstOrFail();
        $owner = $job->client->contacts()->first();
        $stranger = ClientContact::factory()->create(['company_id' => $this->company->id, 'user_id' => $this->user->id, 'client_id' => $this->client->id, 'is_primary' => false]);

        $this->actingAs($owner, 'contact')->get(route('client.ops.receipts.index'))->assertOk()->assertSee($receipt->receipt_number);
        $this->actingAs($stranger, 'contact')->get(route('client.ops.receipts.index'))->assertOk()->assertDontSee($receipt->receipt_number);
        $this->actingAs($stranger, 'contact')->get(route('client.ops.receipts.show', $receipt->hashed_id))->assertNotFound();
    }

    public function test_login_uses_invoice_ninja_credentials_and_writes_audit_log(): void
    {
        auth()->guard('user')->logout();

        $this->get(route('ops.login'))->assertOk()->assertSee('Sign in');
        $this->get(route('ops.dashboard'))->assertRedirect(route('ops.login'));
        $this->post(route('ops.login.submit'), ['email' => $this->user->email, 'password' => 'wrong'])->assertSessionHasErrors('email');
        $this->post(route('ops.login.submit'), ['email' => $this->user->email, 'password' => 'ALongAndBriliantPassword'])
            ->assertSessionHasNoErrors()->assertRedirect(route('ops.dashboard'));

        $this->assertAuthenticatedAs($this->user, 'user');
        $this->assertTrue(OpsAuditLog::where('action', 'auth.login')->where('user_id', $this->user->id)->exists());
    }
}
