<?php

namespace Tests\Feature\PCFix;

use App\Models\Client;
use App\Models\Invoice;
use App\Models\Quote;
use App\Models\Ops\BillingJob;
use App\Models\Ops\IntegrationEvent;
use App\Models\Ops\OpsAuditLog;
use App\Services\Ops\BillingJobService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Tests\MockAccountData;
use Tests\TestCase;

/**
 * TO-BE processes 1 and 2 (billing side): validated customers with duplicate
 * detection, standardized quotations, digital approval with an approval
 * record, additional-repair quotations, and automatic invoicing on completion.
 */
class BillingWorkflowTest extends TestCase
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

    public function test_customer_resolve_validates_matches_flags_and_creates_without_duplicates(): void
    {
        $email = 'maria.' . Str::lower(Str::random(6)) . '@example.com';
        $before = Client::where('company_id', $this->company->id)->count();

        $this->api()->postJson('/api/v1/pcfix/customers/resolve', ['customer_name' => 'Maria Santos'])->assertStatus(422)->assertJsonValidationErrors(['email', 'phone']);
        $this->api()->postJson('/api/v1/pcfix/customers/resolve', ['customer_name' => 'Maria Santos', 'email' => 'not-an-email'])->assertStatus(422);

        $created = $this->api()->postJson('/api/v1/pcfix/customers/resolve', ['customer_name' => 'Maria Santos', 'email' => $email, 'phone' => '0918 555 0101', 'address' => 'Calapan City'])
            ->assertCreated()->assertJsonPath('status', 'created');
        $clientId = $created->json('client.id');

        // Same email in different case -> existing client, nothing created.
        $this->api()->postJson('/api/v1/pcfix/customers/resolve', ['customer_name' => 'M. Santos', 'email' => strtoupper($email)])
            ->assertOk()->assertJsonPath('status', 'matched')->assertJsonPath('client.id', $clientId);

        // Same phone written differently -> existing client.
        $this->api()->postJson('/api/v1/pcfix/customers/resolve', ['customer_name' => 'Maria S', 'phone' => '+63 918 555 0101'])
            ->assertOk()->assertJsonPath('status', 'matched')->assertJsonPath('client.id', $clientId);

        // Only a similar name -> staff/system must decide; nothing created.
        $review = $this->api()->postJson('/api/v1/pcfix/customers/resolve', ['customer_name' => 'Maria Santos', 'email' => 'other.' . Str::random(5) . '@example.com'])
            ->assertStatus(409)->assertJsonPath('status', 'review');
        $this->assertSame($clientId, $review->json('candidates.0.client_id'));
        $this->assertSame('weak', $review->json('candidates.0.match'));

        $this->api()->postJson('/api/v1/pcfix/customers/resolve', ['customer_name' => 'Maria Santos', 'email' => 'other2.' . Str::random(5) . '@example.com', 'force_create' => true])
            ->assertCreated()->assertJsonPath('status', 'created');

        $this->assertSame($before + 2, Client::where('company_id', $this->company->id)->count());
        $this->assertSame(2, IntegrationEvent::where('company_id', $this->company->id)->where('event', 'customer.created')->count());
        $this->assertTrue(OpsAuditLog::where('action', 'customer.created')->exists());
    }

    public function test_service_job_flow_template_quote_digital_approval_additional_repairs_and_automatic_invoice(): void
    {
        // auto_convert_quote is ON: job quotes must still not be converted at approval.
        $settings = $this->company->settings;
        $settings->auto_convert_quote = true;
        $this->company->settings = $settings;
        $this->company->save();

        $client = $this->customer();
        $template = $this->template();

        $open = $this->api()->postJson('/api/v1/pcfix/jobs', [
            'client_id' => $client->hashed_id, 'external_system' => 'service', 'external_reference' => 'RJ-2026-00042', 'title' => 'ThinkPad E14 - no power',
        ])->assertCreated()->assertJsonPath('data.status', 'open')->assertJsonPath('data.repair_may_begin', false);
        $jobId = $open->json('data.id');

        // Idempotent: the service system may retry.
        $this->api()->postJson('/api/v1/pcfix/jobs', [
            'client_id' => $client->hashed_id, 'external_system' => 'service', 'external_reference' => 'RJ-2026-00042', 'title' => 'retry',
        ])->assertOk()->assertJsonPath('data.id', $jobId);

        $this->api()->getJson('/api/v1/pcfix/quote-templates')->assertOk()->assertJsonFragment(['name' => $template->name, 'total' => 3300.0]);

        $q1 = $this->api()->postJson("/api/v1/pcfix/jobs/{$jobId}/quotes", ['template_id' => $template->hashed_id, 'send_email' => false])
            ->assertCreated()->assertJsonPath('data.status', 'awaiting_approval')->assertJsonPath('data.kind', 'initial')->assertJsonPath('job.status', 'awaiting_approval');
        $quote1 = Quote::find($this->decodePrimaryKey($q1->json('data.id')));
        $this->assertEquals(3300.0, (float) $quote1->amount, 'Invoice Ninja calc engine priced the template');
        $this->assertSame('RJ-2026-00042', $quote1->po_number);
        $this->assertGreaterThan(0, $quote1->invitations()->count(), 'approvable in the client portal');

        // Only one open quotation at a time.
        $this->api()->postJson("/api/v1/pcfix/jobs/{$jobId}/quotes", ['line_items' => [['description' => 'x', 'quantity' => 1, 'unit_price' => 1]]])->assertStatus(422);
        // Completion before approval is refused.
        $this->api()->postJson("/api/v1/pcfix/jobs/{$jobId}/complete", [])->assertStatus(422);

        $this->portalApprove($quote1);

        $quote1->refresh();
        $this->assertSame(Quote::STATUS_APPROVED, (int) $quote1->status_id, 'not auto-converted');
        $this->assertNull($quote1->invoice_id);
        $link = $this->link($quote1);
        $this->assertSame('approved', $link->decision);
        $this->assertSame('portal', $link->decision_channel);
        $this->assertSame($client->contacts->first()->id, $link->decided_by_contact_id);
        $this->assertNotNull($link->decided_at);

        $this->api()->getJson("/api/v1/pcfix/jobs/{$jobId}")->assertOk()
            ->assertJsonPath('data.status', 'approved')->assertJsonPath('data.repair_may_begin', true)
            ->assertJsonPath('data.quotes.0.approval.decision', 'approved')->assertJsonPath('data.quotes.0.approval.channel', 'portal');
        $this->assertTrue(IntegrationEvent::where('event', 'quote.approved')->where('subject_id', $this->decodePrimaryKey($jobId))->exists());

        // Additional repairs found during service: reason required, linked to the approved quote.
        $this->api()->postJson("/api/v1/pcfix/jobs/{$jobId}/quotes", ['kind' => 'additional', 'line_items' => [['description' => 'Replace hinge', 'quantity' => 1, 'unit_price' => 700]]])
            ->assertStatus(422)->assertJsonValidationErrors('reason');
        $q2 = $this->api()->postJson("/api/v1/pcfix/jobs/{$jobId}/quotes", [
            'kind' => 'additional', 'reason' => 'Broken hinge found during repair', 'send_email' => false,
            'line_items' => [['product_key' => 'HINGE', 'description' => 'Replace hinge', 'quantity' => 1, 'unit_price' => 700, 'type' => 'product']],
        ])->assertCreated()->assertJsonPath('data.kind', 'additional')->assertJsonPath('data.parent_quote_id', $quote1->hashed_id)->assertJsonPath('job.status', 'awaiting_approval');
        $quote2 = Quote::find($this->decodePrimaryKey($q2->json('data.id')));

        $this->api()->postJson("/api/v1/pcfix/jobs/{$jobId}/complete", [])->assertStatus(422)->assertJsonValidationErrors('quote');

        $this->portalApprove($quote2);

        $done = $this->api()->postJson("/api/v1/pcfix/jobs/{$jobId}/complete", ['summary' => 'Board repaired, hinge replaced', 'send_email' => false])
            ->assertCreated()->assertJsonPath('created', true)->assertJsonPath('job.status', 'invoiced');
        $invoice = Invoice::find($this->decodePrimaryKey($done->json('data.id')));

        $this->assertEquals(4000.0, (float) $invoice->amount, '3300 + 700 approved');
        $this->assertSame('RJ-2026-00042', $invoice->po_number);
        $this->assertSame(Invoice::STATUS_SENT, (int) $invoice->status_id);
        $this->assertCount(3, (array) $invoice->line_items);
        $this->assertSame(Quote::STATUS_CONVERTED, (int) $quote1->fresh()->status_id);
        $this->assertSame($invoice->id, (int) $quote2->fresh()->invoice_id);

        // Retried completion returns the same invoice.
        $this->api()->postJson("/api/v1/pcfix/jobs/{$jobId}/complete", [])->assertOk()->assertJsonPath('created', false)->assertJsonPath('data.id', $invoice->hashed_id);
        $this->assertSame(1, Invoice::where('client_id', $client->id)->count());

        $created = IntegrationEvent::where('event', 'invoice.created')->where('subject_id', $invoice->id)->first();
        $this->assertNotNull($created);
        $this->assertSame('RJ-2026-00042', $created->payload['data']['jobs'][0]['external_reference']);
    }

    public function test_rejection_withdrawal_cancellation_and_business_rules(): void
    {
        $job = $this->openJob();
        $service = app(BillingJobService::class);

        $q1 = $this->quoteFor($job, 1500);
        $this->portalReject($q1, 'Too expensive');

        $job->refresh();
        $this->assertSame('declined', $job->status);
        $this->assertSame('rejected', $this->link($q1)->decision);
        $this->assertSame('Too expensive', $this->link($q1)->decision_notes);
        $this->assertTrue(IntegrationEvent::where('company_id', $this->company->id)->where('event', 'quote.rejected')->exists());

        // No approved quote -> no additional quotation, no invoice.
        try {
            $this->quoteFor($job, 100, 'additional', 'extra');
            $this->fail('additional quotation without an approved one must fail');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('kind', $e->errors());
        }

        // Revised quotation, then withdrawn by staff.
        $q2 = $this->quoteFor($job, 1200);
        $this->assertSame('awaiting_approval', $job->fresh()->status);
        $this->actAs($this->user);
        $service->withdrawQuote($this->link($q2), $this->user);
        $this->assertSame(Quote::STATUS_CANCELLED, (int) $q2->fresh()->status_id);
        $this->assertSame('declined', $job->fresh()->status);

        // A withdrawn quote approved later (stale link) does not change anything.
        $this->assertFalse($service->recordDecision(Quote::factory()->create(['company_id' => $this->company->id, 'user_id' => $this->user->id, 'client_id' => $job->client_id]), 'approved', 'staff'));

        $service->cancel($job, $this->user, 'Customer took the unit home');
        $this->assertSame('cancelled', $job->fresh()->status);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $service->complete($job->fresh(), $this->user);
    }

    public function test_staff_console_registers_customer_quotes_and_invoices_on_completion(): void
    {
        $email = 'walkin.' . Str::lower(Str::random(6)) . '@example.com';

        // Neither email nor phone -> rejected by validation.
        $this->console($this->user)->post(route('ops.customers.store'), ['customer_name' => 'Pedro Walkin'])->assertSessionHasErrors(['email', 'phone']);
        $this->console($this->user)->post(route('ops.customers.store'), ['customer_name' => 'Pedro Walkin', 'email' => $email, 'phone' => '0919 222 3333'])->assertRedirect();
        $client = Client::where('company_id', $this->company->id)->where('name', 'Pedro Walkin')->firstOrFail();

        // Registering again with the same phone opens the existing profile.
        $this->console($this->user)->post(route('ops.customers.store'), ['customer_name' => 'Pedro W', 'phone' => '09192223333'])
            ->assertRedirect(route('ops.customers.show', $client->hashed_id));
        $this->assertSame(1, Client::where('company_id', $this->company->id)->where('name', 'like', 'Pedro W%')->count());

        $this->console($this->user)->post(route('ops.jobs.store'), ['client' => $client->hashed_id, 'external_system' => 'manual', 'title' => 'Printer cleaning'])->assertRedirect();
        $job = BillingJob::where('client_id', $client->id)->firstOrFail();
        $this->assertStringStartsWith('MAN-', $job->external_reference);
        $this->assertStringStartsWith('BJ-', $job->job_number);

        $this->console($this->user)->post(route('ops.jobs.quote', $job->hashed_id), [
            'mode' => 'custom', 'kind' => 'initial', 'send' => '0',
            'lines' => [['kind' => 'fee', 'description' => 'Printer cleaning', 'quantity' => 1, 'price' => 450], ['kind' => 'labor', 'description' => 'Labor', 'quantity' => 0.5, 'price' => 500]],
        ])->assertSessionHasNoErrors();
        $quote = $job->fresh()->quotes()->first();
        $this->assertEquals(700.0, (float) $quote->amount);

        // Staff approval in the Invoice Ninja admin app (no contact session) -> recorded as staff.
        $this->actAs($this->user);
        $quote->fresh()->service()->approve()->save();
        $this->assertSame('staff', $this->link($quote)->decision_channel);

        $this->console($this->user)->get(route('ops.jobs.show', $job->hashed_id))->assertOk()->assertSee('Customer approval recorded')->assertSee($quote->number);
        $this->console($this->user)->post(route('ops.jobs.complete', $job->hashed_id), ['summary' => 'Cleaned', 'send' => '0'])->assertSessionHasNoErrors();

        $job->refresh();
        $this->assertSame('invoiced', $job->status);
        $this->assertEquals(700.0, (float) $job->invoice->amount);
        $this->console($this->user)->get(route('ops.jobs.show', $job->hashed_id))->assertOk()->assertSee($job->invoice->number);
    }
}
