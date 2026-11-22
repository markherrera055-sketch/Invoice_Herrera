<?php

namespace Tests\Feature\PCFix;

use App\Factory\CompanyUserFactory;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\CompanyToken;
use App\Models\CompanyUser;
use App\Models\Quote;
use App\Models\User;
use App\Models\Ops\BillingJob;
use App\Models\Ops\JobQuote;
use App\Models\Ops\QuoteTemplate;
use App\Services\Ops\BillingJobService;
use App\Services\Ops\QuoteBuilder;
use App\Utils\TruthSource;
use Illuminate\Support\Str;

/**
 * Shared fixtures for the PCFix billing tests (built on MockAccountData).
 */
trait PCFixTestHelpers
{
    /** Create a company user with a billing role and an API token. */
    protected function makeStaff(string $role, ?int $company_id = null): User
    {
        $company_id ??= $this->company->id;

        $user = User::factory()->create([
            'account_id' => $this->account->id,
            'email' => Str::random(10) . '@pcfix.test',
            'confirmation_code' => Str::random(10),
        ]);

        $cu = CompanyUserFactory::create($user->id, $company_id, $this->account->id);
        $cu->is_owner = false;
        $cu->is_admin = false;
        $cu->is_locked = false;
        $cu->ops_role = $role;
        $cu->permissions = '';
        $cu->save();

        $token = new CompanyToken();
        $token->user_id = $user->id;
        $token->company_id = $company_id;
        $token->account_id = $this->account->id;
        $token->name = 'pcfix test';
        $token->token = Str::random(64);
        $token->is_system = true;
        $token->save();

        return $user;
    }

    protected function tokenFor(User $user): string
    {
        return CompanyToken::query()->where('user_id', $user->id)->where('company_id', $this->company->id)->value('token');
    }

    protected function api(?User $user = null)
    {
        return $this->withHeaders([
            'X-API-TOKEN' => $user ? $this->tokenFor($user) : $this->token,
            'X-Requested-With' => 'XMLHttpRequest',
        ]);
    }

    /** Put a user in the request context, as OpsAuthenticate / TokenAuth would. */
    protected function actAs(User $user): void
    {
        $cu = CompanyUser::query()->where('user_id', $user->id)->where('company_id', $this->company->id)->first();
        $token = CompanyToken::query()->where('user_id', $user->id)->where('company_id', $this->company->id)->first();
        $token->setRelation('cu', $cu);

        $truth = new TruthSource();
        app()->instance(TruthSource::class, $truth);
        $truth->setCompanyUser($cu);
        $truth->setUser($user);
        $truth->setCompany($this->company);
        $truth->setCompanyToken($token);

        $user->setCompany($this->company);
        auth()->guard('user')->setUser($user);
        auth()->setUser($user);
    }

    /** Hit the billing console as a user (session guard). */
    protected function console(User $user)
    {
        return $this->actingAs($user, 'user')->withSession(['ops_company_id' => $this->company->id]);
    }

    /** A fresh customer with one emailable contact (keeps balances independent of MockAccountData). */
    protected function customer(array $contact = []): Client
    {
        $client = Client::factory()->create(['company_id' => $this->company->id, 'user_id' => $this->user->id, 'balance' => 0, 'paid_to_date' => 0, 'name' => 'Cust ' . Str::random(6)]);

        ClientContact::factory()->create(array_merge([
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'client_id' => $client->id,
            'is_primary' => true,
            'send_email' => true,
            'email' => Str::random(8) . '@customer.test',
            'phone' => '0917' . random_int(1000000, 9999999),
        ], $contact));

        return $client->fresh(['contacts']);
    }

    protected function template(array $lines = [['LABOR', 'Diagnostics and repair labor', 800, 1, '2'], ['SSD-512', 'SSD 512GB', 2500, 1, '1']]): QuoteTemplate
    {
        $t = new QuoteTemplate();
        $t->company_id = $this->company->id;
        $t->user_id = $this->user->id;
        $t->name = 'Template ' . Str::random(5);
        $t->category = 'Hardware';
        $t->lines = array_map(fn ($l) => ['product_key' => $l[0], 'notes' => $l[1], 'cost' => $l[2], 'quantity' => $l[3], 'type_id' => $l[4]], $lines);
        $t->valid_days = 15;
        $t->is_active = true;
        $t->save();

        return $t;
    }

    protected function openJob(?Client $client = null, ?string $ref = null): BillingJob
    {
        $this->actAs($this->user);

        [$job] = app(BillingJobService::class)->open($this->company, $this->user, $client ?? $this->customer(), [
            'external_system' => 'service',
            'external_reference' => $ref ?? 'RJ-' . Str::upper(Str::random(6)),
            'title' => 'Laptop repair',
        ]);

        return $job;
    }

    protected function quoteFor(BillingJob $job, float $price = 1000, string $kind = 'initial', ?string $reason = null): Quote
    {
        $this->actAs($this->user);
        $link = app(BillingJobService::class)->issueQuote($job, $this->user, [QuoteBuilder::line('LABOR', 'Work', $price, 1, '2')], $kind, null, $reason, false);

        return $link->quote->fresh();
    }

    /** Customer approves in the client portal (contact guard), as the portal controller does. */
    protected function portalApprove(Quote $quote): void
    {
        $contact = $quote->client->contacts()->first();
        auth()->guard('contact')->setUser($contact);
        $quote->fresh()->service()->approve($contact)->save();
        auth()->guard('contact')->forgetUser();
    }

    protected function portalReject(Quote $quote, string $notes): void
    {
        $contact = $quote->client->contacts()->first();
        auth()->guard('contact')->setUser($contact);
        $quote->fresh()->service()->reject($contact, $notes)->save();
        auth()->guard('contact')->forgetUser();
    }

    /** Approved + completed job with an invoice. */
    protected function invoicedJob(float $price = 1000, ?Client $client = null): BillingJob
    {
        $job = $this->openJob($client);
        $this->portalApprove($this->quoteFor($job, $price));
        $this->actAs($this->user);
        app(BillingJobService::class)->complete($job, $this->user, 'done', false);

        return $job->fresh(['invoice']);
    }

    protected function link(Quote $quote): JobQuote
    {
        return JobQuote::query()->where('quote_id', $quote->id)->firstOrFail();
    }
}
