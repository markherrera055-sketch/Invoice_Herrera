<?php

namespace App\Console\Commands;

use App\Libraries\MultiDB;
use App\Models\Company;
use App\Services\Ops\ReminderService;
use Illuminate\Console\Command;

/**
 * Daily billing automation: SMS / Messenger payment reminders for invoices due
 * soon and overdue (email reminders run on Invoice Ninja's native reminder
 * engine). Every reminder is de-duplicated per invoice, channel and interval.
 */
class PCFixDaily extends Command
{
    protected $signature = 'pcfix:daily';

    protected $description = 'PCFix billing: multi-channel payment reminders (SMS, Messenger)';

    public function handle(ReminderService $reminders): int
    {
        $dbs = config('ninja.db.multi_db_enabled') ? MultiDB::$dbs : [null];

        foreach ($dbs as $db) {
            if ($db) {
                MultiDB::setDB($db);
            }

            Company::query()->where('is_disabled', false)->each(function (Company $company) use ($reminders) {
                $r = $reminders->runDaily($company);
                $this->info("{$company->present()->name()}: {$r['due_soon']} due-soon and {$r['overdue']} overdue reminders sent");
            });
        }

        return self::SUCCESS;
    }
}
