<?php

namespace App\Console\Commands;

use App\Libraries\MultiDB;
use App\Services\Ops\Odoo\OdooException;
use App\Services\Ops\Odoo\OdooPosSync;
use Illuminate\Console\Command;
use Throwable;

class PCFixOdoo extends Command
{
    protected $signature = 'pcfix:odoo
        {action : check | sync | status}
        {--company= : Invoice Ninja company id when more than one exists}
        {--dry-run : inspect new orders without writing Invoice Ninja records}';

    protected $description = 'Check and synchronize completed Odoo POS orders into Invoice Ninja';

    public function handle(): int
    {
        if (config('ninja.db.multi_db_enabled')) {
            MultiDB::setDB(MultiDB::$dbs[0]);
        }

        try {
            return match ((string) $this->argument('action')) {
                'check' => $this->check(),
                'sync' => $this->sync(),
                'status' => $this->status(),
                default => $this->invalid(),
            };
        } catch (OdooException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            report($e);
            $this->error('Odoo POS command failed. Check the Laravel log for details.');

            return self::FAILURE;
        }
    }

    private function check(): int
    {
        $companyId = $this->companyId();
        $result = app(OdooPosSync::class)->check($companyId);
        $version = $result['version'];

        $this->info("Odoo server: {$version}; authenticated and configured model permissions verified.");
        $this->line('Odoo company: ' . $result['odoo_company']['name'] . ' (#' . $result['odoo_company']['id'] . ')');
        $this->line('Invoice Ninja company: #' . $result['invoice_ninja_company']->id);
        $this->line('Model fields confirmed:');

        foreach ($result['models'] as $model => $fields) {
            $this->line('  ' . $model . ': ' . implode(', ', array_keys($fields)));
        }

        $this->info($result['checkpoint_created']
            ? 'New-only checkpoint initialized; orders created or changed before this check will not be imported.'
            : 'Existing synchronization checkpoint retained.');
        $this->line('Odoo integration is ' . (config('pcfix.odoo.enabled') ? 'enabled.' : 'disabled pending activation.'));

        return self::SUCCESS;
    }

    private function sync(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        if (! $dryRun && ! config('pcfix.odoo.enabled')) {
            $this->error('Odoo synchronization is disabled. Set ODOO_ENABLED=true only after secure transport and readiness checks.');

            return self::FAILURE;
        }

        $summary = app(OdooPosSync::class)->sync($dryRun, $this->companyId());
        $this->table(
            ['Result', 'Count'],
            collect($summary)->map(fn ($value, $key) => [$key, is_bool($value) ? ($value ? 'yes' : 'no') : $value])->values()->all()
        );

        if ($summary['failed'] > 0) {
            $this->error('Some orders failed and will be retried on the next sync.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function status(): int
    {
        $result = app(OdooPosSync::class)->status();
        $this->line('Enabled: ' . ($result['enabled'] ? 'yes' : 'no'));
        $this->line('URL: ' . ($result['url'] ?: '(not configured)'));
        $this->line('Database: ' . ($result['database'] ?: '(not configured)'));
        $this->line('Order statuses: ' . (json_encode($result['orders']) ?: '{}'));
        $this->line('Payment statuses: ' . (json_encode($result['payments']) ?: '{}'));

        if ($result['checkpoints']->isEmpty()) {
            $this->warn('No synchronization checkpoint exists. The first check/sync will set a new-only baseline.');
        } else {
            foreach ($result['checkpoints'] as $checkpoint) {
                $this->line(sprintf(
                    'Checkpoint company #%d / Odoo %s company #%d: cursor %s / order %d; last sync %s',
                    $checkpoint->company_id,
                    $checkpoint->odoo_database,
                    $checkpoint->odoo_company_id,
                    $checkpoint->cursor_write_date,
                    $checkpoint->cursor_order_id,
                    $checkpoint->last_sync_at ?: 'never'
                ));
            }
        }

        return self::SUCCESS;
    }

    private function companyId(): ?int
    {
        $value = $this->option('company');
        if ($value === null || $value === '') {
            return null;
        }

        if (! ctype_digit((string) $value) || (int) $value < 1) {
            throw new OdooException('--company must be a positive Invoice Ninja company id.');
        }

        return (int) $value;
    }

    private function invalid(): int
    {
        $this->error('Unknown action. Use check, sync, or status.');

        return self::INVALID;
    }
}
