<?php

namespace App\Console\Commands;

use App\Libraries\MultiDB;
use App\Services\Ops\IntegrationHub;
use Illuminate\Console\Command;

/**
 * Delivers pending billing events to the other PCFix systems and retries
 * failed deliveries with back-off (scheduled every five minutes).
 */
class PCFixIntegrations extends Command
{
    protected $signature = 'pcfix:integrations';

    protected $description = 'PCFix billing: deliver / retry integration events (webhooks)';

    public function handle(): int
    {
        $dbs = config('ninja.db.multi_db_enabled') ? MultiDB::$dbs : [null];

        foreach ($dbs as $db) {
            if ($db) {
                MultiDB::setDB($db);
            }

            [$ok, $bad] = IntegrationHub::deliverDue();
            $this->info("Delivered {$ok}, still pending/failed {$bad}");
        }

        return self::SUCCESS;
    }
}
