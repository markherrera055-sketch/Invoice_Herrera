<?php

namespace App\Providers;

use App\Events\Invoice\InvoiceWasCreated;
use App\Events\Payment\PaymentWasCreated;
use App\Events\Quote\QuoteWasApproved;
use App\Events\Quote\QuoteWasMarkedApproved;
use App\Events\Quote\QuoteWasRejected;
use App\Listeners\Ops\AkauntingSyncListener;
use App\Listeners\Ops\InvoiceCreatedListener;
use App\Listeners\Ops\PaymentReceivedListener;
use App\Listeners\Ops\QuoteDecisionListener;
use App\Models\User;
use App\Services\Ops\OpsAccess;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Registers the PCFix Hub billing system on top of Invoice Ninja without
 * modifying Invoice Ninja's own providers.
 */
class PCFixServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (! config('pcfix.enabled')) {
            return;
        }

        // One Gate per billing ability: "ops.payments.record", ...
        foreach (array_keys(config('pcfix.abilities')) as $ability) {
            Gate::define('ops.' . $ability, fn (User $user) => OpsAccess::userCan($user, $ability));
        }

        // Native Invoice Ninja events -> approval records, receipts, integration events.
        Event::listen(QuoteWasApproved::class, [QuoteDecisionListener::class, 'approved']);
        Event::listen(QuoteWasMarkedApproved::class, [QuoteDecisionListener::class, 'approved']);
        Event::listen(QuoteWasRejected::class, [QuoteDecisionListener::class, 'rejected']);
        Event::listen(PaymentWasCreated::class, [PaymentReceivedListener::class, 'handle']);
        Event::listen(InvoiceWasCreated::class, [InvoiceCreatedListener::class, 'handle']);

        // Customer / invoice / payment changes -> Akaunting (one-way, only when AKAUNTING_ENABLED).
        foreach (AkauntingSyncListener::events() as $event) {
            Event::listen($event, [AkauntingSyncListener::class, 'handle']);
        }

        $this->app->booted(function () {
            $schedule = $this->app->make(Schedule::class);
            $schedule->command('pcfix:daily')->dailyAt('08:00')->name('pcfix-daily')->withoutOverlapping();
            $schedule->command('pcfix:integrations')->everyFiveMinutes()->name('pcfix-integrations')->withoutOverlapping();
            $interval = max(1, min(60, (int) config('pcfix.odoo.sync_interval', 5)));
            $schedule->command('pcfix:odoo sync')
                ->cron($interval === 60 ? '0 * * * *' : '*/' . $interval . ' * * * *')
                ->name('pcfix-odoo-sync')
                ->withoutOverlapping()
                ->when(fn () => (bool) config('pcfix.odoo.enabled'));
        });

        if (! $this->app->routesAreCached()) {
            Route::middleware('web')->group(base_path('routes/ops.php'));
            Route::middleware('client')->group(base_path('routes/ops_portal.php'));
            Route::prefix('')->middleware('api')->group(base_path('routes/ops_api.php'));
        }

        $this->loadViewsFrom(resource_path('views/ops'), 'ops');

        if ($this->app->runningInConsole()) {
            $this->commands([
                \App\Console\Commands\PCFixDaily::class,
                \App\Console\Commands\PCFixIntegrations::class,
                \App\Console\Commands\PCFixAkaunting::class,
                \App\Console\Commands\PCFixOdoo::class,
            ]);
        }
    }
}
