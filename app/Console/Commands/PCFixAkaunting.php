<?php

namespace App\Console\Commands;

use App\Libraries\MultiDB;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Ops\AkauntingLink;
use App\Models\Ops\IntegrationEvent;
use App\Services\Ops\Akaunting\AkauntingClient;
use App\Services\Ops\Akaunting\AkauntingException;
use App\Services\Ops\Akaunting\AkauntingSync;
use App\Services\Ops\IntegrationHub;
use App\Services\Ops\PaymentMethods;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Invoice Ninja -> Akaunting tooling.
 *
 *   pcfix:akaunting check                   connection, permissions and every configured id
 *   pcfix:akaunting backfill --dry-run      what would be synced (no API writes)
 *   pcfix:akaunting backfill                sync existing customers, invoices and payments
 *   pcfix:akaunting retry                   re-deliver failed Akaunting outbox events
 *
 * Backfill is safe to repeat and resumable: records whose payload has not
 * changed since the last successful sync make no API call.
 */
class PCFixAkaunting extends Command
{
    protected $signature = 'pcfix:akaunting
        {action : check | backfill | retry}
        {--company= : Invoice Ninja company id (required when there is more than one company)}
        {--entity=all : customers | invoices | payments | all}
        {--invoice= : only this invoice id (requires --entity=invoices)}
        {--since= : only records dated on or after this date (Y-m-d)}
        {--chunk=100 : records per batch}
        {--limit=0 : stop after this many records per entity (0 = no limit)}
        {--failed-only : only records whose last sync failed}
        {--dry-run : report what would be synced without calling Akaunting}';

    protected $description = 'PCFix billing: Akaunting connection check, backfill and retry (one-way, Invoice Ninja -> Akaunting)';

    private array $summary = [];

    private array $errors = [];

    public function handle(): int
    {
        if (config('ninja.db.multi_db_enabled')) {
            MultiDB::setDB(MultiDB::$dbs[0]);
        }

        return match ($this->argument('action')) {
            'check' => $this->check(),
            'backfill' => $this->backfill(),
            'retry' => $this->retry(),
            default => $this->invalid(),
        };
    }

    private function invalid(): int
    {
        $this->error('Unknown action. Use check, backfill or retry.');

        return self::INVALID;
    }

    /* ------------------------------------------------------------------ */

    private function check(): int
    {
        // The check works while the sync is still disabled, so the connection can be verified first.
        $settings = array_merge((array) config('pcfix.akaunting'), ['enabled' => true]);
        $client = new AkauntingClient($settings);
        $sync = new AkauntingSync($client);
        $ok = true;

        $this->line('Akaunting: ' . ($client->baseUrl() ?: '(AKAUNTING_BASE_URL not set)') . '   company: ' . (config('pcfix.akaunting.company_id') ?: '(not set)')
            . '   sync: ' . (config('pcfix.akaunting.enabled') ? 'ENABLED' : 'disabled'));

        foreach ($sync->configurationErrors() as $error) {
            $this->report(false, $error, $ok);
        }

        // Mappings (local check, no API call).
        $this->line('Mappings:');

        foreach ((array) config('pcfix.akaunting.methods') as $key => $m) {
            $mapped = ctype_digit((string) ($m['account_id'] ?? '')) && filled($m['payment_method'] ?? null);
            $mapped
                ? $this->info(sprintf('  ✓ %-13s account #%s, method %s', $key, $m['account_id'], $m['payment_method']))
                : $this->warn(sprintf('  ! %-13s not mapped: payments with this method will stop with a configuration error', $key));
        }

        $items = AkauntingSync::parseMap(config('pcfix.akaunting.item_map'));
        $default = config('pcfix.akaunting.default_item_id');
        $this->line('  items: ' . ($items ? collect($items)->map(fn ($id, $k) => "{$k}=#{$id}")->implode(', ') : '(none)') . '; default item: ' . ($default ?: '(none: unmapped products stop the sync)'));
        $taxes = AkauntingSync::parseMap(config('pcfix.akaunting.tax_map'));
        $inclusive = AkauntingSync::parseMap(config('pcfix.akaunting.inclusive_tax_map'));
        $this->line('  taxes: ' . ($taxes ? collect($taxes)->map(fn ($id, $k) => "{$k}=#{$id}")->implode(', ') : '(none: taxed invoices stop the sync)') . ($inclusive ? '; inclusive: ' . collect($inclusive)->map(fn ($id, $k) => "{$k}=#{$id}")->implode(', ') : ''));

        if ($client->configurationErrors()) {
            $this->error('The connection settings are incomplete, or neither HTTPS nor the SSH tunnel: no request was sent.');

            return self::FAILURE;
        }

        $this->line('Transport: ' . ($client->viaTunnel() ? 'SSH tunnel, local end ' . $client->endpoint() : 'direct to ' . $client->baseUrl())
            . '   Host header: ' . ($client->hostHeader() ?? '(from URL)') . '   X-Company: ' . config('pcfix.akaunting.company_id'));

        try {
            $client->get('ping');
            if ($client->viaTunnel()) {
                $this->info('  ✓ SSH tunnel up, Akaunting API answering');
            }
            $this->info('  ✓ Authenticated (Basic auth: API Key / API Token accepted by GET /api/ping)');
            $company = $client->companyCheck();   // ping alone does not prove access to the company
            $this->info('  ✓ Company #' . $company['company_id'] . ' accessible (X-Company header, customer scope)'
                . ($company['verified_rows'] ? '; returned data belongs to company #' . $company['company_id'] : '; no customer yet to confirm company_id from data'));
        } catch (AkauntingException $e) {
            $this->report(false, $e->getMessage(), $ok);
            $this->line(match ($e->kind) {
                AkauntingException::KIND_TUNNEL_UNAVAILABLE => '  → Start or check the tunnel on the billing host: sudo systemctl status akaunting-tunnel',
                AkauntingException::KIND_API_UNAVAILABLE => '  → The tunnel answered but Akaunting did not: ask the Akaunting administrator whether Akaunting is running.',
                AkauntingException::KIND_TIMEOUT => '  → Timed out: check the tunnel (journalctl -u akaunting-tunnel) and AKAUNTING_TIMEOUT.',
                AkauntingException::KIND_AUTH_FAILED => '  → Check AKAUNTING_API_KEY (integration user email) / AKAUNTING_API_TOKEN (its generated password) with the Akaunting administrator.',
                null => str_contains($e->getMessage(), 'AKAUNTING_HOST_HEADER') ? '  → Set AKAUNTING_HOST_HEADER to the host Akaunting trusts (agreed: 52.63.128.244).' : '',
                AkauntingException::KIND_FORBIDDEN => '  → Ask the Akaunting administrator to give the integration user read-api and customer permissions in company #' . config('pcfix.akaunting.company_id') . ' (X-Company).',
                default => '',
            });

            return self::FAILURE;
        }

        // Best effort: confirm the mapped ids exist (the API user may not be allowed to list these).
        $this->verifyIds($client, 'categories', [(int) config('pcfix.akaunting.income_category_id')], 'income category', $ok);
        $this->verifyIds($client, 'accounts', collect((array) config('pcfix.akaunting.methods'))->pluck('account_id')->filter(fn ($v) => ctype_digit((string) $v))->map(fn ($v) => (int) $v)->unique()->all(), 'account', $ok);
        $this->verifyIds($client, 'taxes', array_unique(array_merge(array_values($taxes), array_values($inclusive))), 'tax', $ok);
        $this->verifyIds($client, 'items', array_unique(array_merge(array_values($items), ctype_digit((string) $default) ? [(int) $default] : [])), 'item', $ok);

        $ok ? $this->info('Akaunting is ready.') : $this->warn('Fix the items marked ✗ before enabling the sync.');

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    private function verifyIds(AkauntingClient $client, string $path, array $ids, string $label, bool &$ok): void
    {
        foreach ($ids as $id) {
            try {
                $row = $client->find("{$path}/{$id}");
                $this->report((bool) $row, "{$label} #{$id}" . ($row ? ' = ' . ($row['name'] ?? '') . (isset($row['rate']) ? " ({$row['rate']}%)" : '') : ' not found in Akaunting'), $ok);
            } catch (AkauntingException $e) {
                $this->warn("  ! {$label} #{$id}: could not verify (" . ($e->status ? "HTTP {$e->status}" : 'error') . ')');
            }
        }
    }

    private function report(bool $pass, string $text, bool &$ok): void
    {
        $pass ? $this->info('  ✓ ' . $text) : $this->error('  ✗ ' . $text);
        $ok = $ok && $pass;
    }

    /* ------------------------------------------------------------------ */

    private function backfill(): int
    {
        $entity = (string) $this->option('entity');
        $invoiceId = $this->option('invoice');

        if ($invoiceId !== null) {
            if ($entity !== 'invoices') {
                $this->error('--invoice can only be used with --entity=invoices.');

                return self::INVALID;
            }

            if (! ctype_digit((string) $invoiceId) || (int) $invoiceId < 1) {
                $this->error('--invoice must be a positive Invoice Ninja invoice id.');

                return self::INVALID;
            }
        }

        $company = $this->company();

        if (! $company) {
            return self::FAILURE;
        }

        $dry = (bool) $this->option('dry-run');
        $sync = AkauntingSync::make();

        if (! $dry && ($errors = $sync->configurationErrors())) {
            foreach ($errors as $e) {
                $this->error($e);
            }

            return self::FAILURE;
        }

        $since = $this->option('since');

        if ($since && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $since)) {
            $this->error('--since must be Y-m-d');

            return self::INVALID;
        }

        $this->info(($dry ? '[dry run] ' : '') . "Backfilling company #{$company->id} ({$company->present()->name()}) to Akaunting");

        if (in_array($entity, ['all', 'customers'], true)) {
            $q = Client::query()->where('company_id', $company->id)->where('is_deleted', false);
            $this->syncEntity($company->id, 'customers', 'contact', $q, $dry, fn (Client $c) => $sync->syncClient($c), null, 'created_at');
        }

        if (in_array($entity, ['all', 'invoices'], true)) {
            $q = Invoice::query()->where('company_id', $company->id)->where('is_deleted', false)
                ->whereIn('status_id', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL, Invoice::STATUS_PAID]);

            if ($invoiceId !== null) {
                $target = Invoice::query()->where('company_id', $company->id)
                    ->where('id', (int) $invoiceId)->where('is_deleted', false)->first();

                if (! $target) {
                    $this->error("Invoice #{$invoiceId} not found in company #{$company->id}.");

                    return self::FAILURE;
                }

                if (! in_array((int) $target->status_id, [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL, Invoice::STATUS_PAID], true)) {
                    $status = match ((int) $target->status_id) {
                        Invoice::STATUS_DRAFT => 'draft',
                        Invoice::STATUS_CANCELLED => 'cancelled',
                        Invoice::STATUS_REVERSED => 'reversed',
                        default => 'not issued',
                    };
                    $this->warn("Invoice #{$target->number} is {$status}; only sent, partial, or paid invoices are eligible. No sync attempted.");

                    return $dry ? self::SUCCESS : self::FAILURE;
                }

                $q->whereKey($target->id);
                $this->line("Target invoice #{$target->number} (id {$target->id}).");
            }

            $this->syncEntity($company->id, 'invoices', 'invoice', $q, $dry, fn (Invoice $i) => $sync->syncInvoice($i), null, 'date');
        }

        if (in_array($entity, ['all', 'payments'], true)) {
            $q = Payment::query()->where('company_id', $company->id)->where('is_deleted', false)
                ->whereIn('status_id', [Payment::STATUS_COMPLETED, Payment::STATUS_PARTIALLY_REFUNDED])
                ->whereHas('invoices');
            $this->syncEntity($company->id, 'payments', 'transaction', $q, $dry, fn (Payment $p) => $sync->syncPayment($p), function (Payment $p) {
                return PaymentMethods::forPayment($p) ? null : "Payment {$p->number}: payment method unknown (type {$p->type_id}); GCash/Maya cannot be told apart.";
            }, 'date');
        }

        $this->newLine();
        $this->table(['Entity', 'Already synced', 'Synced now / would sync', 'Skipped', 'Failed', 'Needs review / mismatch'], collect($this->summary)->map(fn ($s, $k) => [$k, $s['unchanged'], $s['ok'], $s['skipped'], $s['failed'], $s['held']])->values()->all());

        foreach (array_slice($this->errors, 0, 30) as $e) {
            $this->error($e);
        }

        if (count($this->errors) > 30) {
            $this->error('... ' . (count($this->errors) - 30) . ' more; see the Akaunting sync page.');
        }

        return $this->errors ? self::FAILURE : self::SUCCESS;
    }

    private function syncEntity(int $companyId, string $label, string $linkEntity, Builder $query, bool $dry, callable $syncOne, ?callable $precheck, string $dateColumn): void
    {
        $this->summary[$label] = ['unchanged' => 0, 'ok' => 0, 'skipped' => 0, 'failed' => 0, 'held' => 0];

        if ($since = $this->option('since')) {
            $query->where($dateColumn, '>=', $since);
        }

        $state = fn (array $ids) => AkauntingLink::query()->forCompany($companyId)->where('entity', $linkEntity)->whereIn('local_id', $ids)->get()->groupBy('local_id');

        if ($this->option('failed-only')) {
            $failed = AkauntingLink::query()->forCompany($companyId)->where('entity', $linkEntity)->where('status', 'failed')->pluck('local_id')->filter()->unique()->all();
            $query->whereIn('id', $failed ?: [0]);
        }

        $limit = max(0, (int) $this->option('limit'));
        $total = $limit ? min($limit, (clone $query)->count()) : (clone $query)->count();
        $this->line("\n{$label}: {$total}");
        $bar = $this->output->createProgressBar($total);
        $done = 0;

        $query->orderBy('id')->chunkById(max(1, (int) $this->option('chunk')), function ($rows) use ($label, $dry, $syncOne, $precheck, $state, $bar, $limit, &$done) {
            $existing = $state($rows->pluck('id')->all());
            $sig = fn ($links) => collect($links)->map(fn ($l) => $l->status . '|' . $l->fingerprint . '|' . $l->synced_at)->sort()->implode(',');

            foreach ($rows as $row) {
                if ($limit && $done >= $limit) {
                    return false;
                }

                $done++;
                $bar->advance();
                $before = $sig($existing->get($row->id, []));

                // Records held for manual review are only retried from the console.
                if (collect($existing->get($row->id, []))->contains(fn ($l) => $l->onHold())) {
                    $this->summary[$label]['held']++;

                    continue;
                }

                if ($precheck && ($problem = $precheck($row))) {
                    $this->summary[$label]['failed']++;
                    $this->errors[] = $problem;

                    continue;
                }

                if ($dry) {
                    $synced = $existing->get($row->id, collect())->every(fn ($l) => $l->status === 'synced') && $existing->has($row->id);
                    $this->summary[$label][$synced ? 'unchanged' : 'ok']++;

                    continue;
                }

                try {
                    $result = $syncOne($row);
                    $after = $sig($state([$row->id])->get($row->id, []));

                    $empty = $result === null || (is_array($result) && ! array_filter($result));

                    $this->summary[$label][match (true) {
                        $after === $before && ! $empty => 'unchanged',
                        $empty => 'skipped',
                        default => 'ok',
                    }]++;
                } catch (AkauntingException $e) {
                    $this->summary[$label][$e->hold ? 'held' : 'failed']++;
                    $this->errors[] = ucfirst(rtrim($label, 's')) . " #{$row->id}: " . $e->getMessage();
                } catch (\Throwable $e) {
                    $this->summary[$label]['failed']++;
                    $this->errors[] = ucfirst(rtrim($label, 's')) . " #{$row->id}: " . $e->getMessage();
                }
            }
        });

        $bar->finish();
    }

    private function company(): ?Company
    {
        if ($id = $this->option('company')) {
            $company = Company::query()->find((int) $id);

            if (! $company) {
                $this->error("Company #{$id} not found.");
            }

            return $company;
        }

        $companies = Company::query()->orderBy('id')->get();

        if ($companies->count() === 1) {
            return $companies->first();
        }

        $this->error('Several companies exist; pass --company=<id>: ' . $companies->map(fn ($c) => "#{$c->id} {$c->present()->name()}")->implode(', '));

        return null;
    }

    /* ------------------------------------------------------------------ */

    private function retry(): int
    {
        $rows = IntegrationEvent::query()->where('target', 'akaunting')->where('status', 'failed')->orderBy('id')->get();
        $ok = 0;

        foreach ($rows as $row) {
            IntegrationHub::retry($row) ? $ok++ : $this->error("{$row->event} #{$row->subject_id}: " . $row->fresh()->last_error);
        }

        $this->info("Re-delivered {$ok} of {$rows->count()} failed Akaunting events.");

        return $ok === $rows->count() ? self::SUCCESS : self::FAILURE;
    }
}
