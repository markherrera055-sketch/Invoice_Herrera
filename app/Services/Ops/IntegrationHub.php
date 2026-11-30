<?php

namespace App\Services\Ops;

use App\Models\Company;
use App\Models\Ops\IntegrationEvent;
use App\Services\Ops\Akaunting\AkauntingException;
use App\Services\Ops\Akaunting\AkauntingSync;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Publishes billing events to the other PCFix systems (service/repair system,
 * Akaunting, sales system) through a transactional outbox.
 *
 *  - emit() writes one ops_integration_events row per subscribed target, inside
 *    the caller's transaction, so an event exists if and only if the billing
 *    change was committed.
 *  - Each row is delivered as a signed JSON POST after commit, and retried with
 *    back-off by `php artisan pcfix:integrations` until it succeeds or reaches
 *    max_attempts.
 *  - When no target subscribes to an event it is still recorded as
 *    "not_configured", so the console shows what would have been sent.
 *  - Targets with a "driver" (Akaunting) are delivered by code instead of a
 *    webhook POST: AkauntingSync pushes the subject's current state through
 *    the Akaunting REST API. Problems a retry cannot fix fail immediately.
 *
 * Event delivery never throws into the billing flow.
 */
class IntegrationHub
{
    private const BACKOFF_MINUTES = [1, 5, 15, 60, 240, 720];

    /**
     * @param string[]|null $only restrict to these targets; nothing is recorded when none of them is active
     */
    public static function emit(Company $company, string $event, array $data, ?Model $subject = null, ?array $only = null): void
    {
        try {
            $targets = self::targetsFor($event);

            if ($only !== null) {
                $targets = array_intersect_key($targets, array_flip($only));

                if (! $targets) {
                    return;
                }
            }

            $uuid = (string) Str::uuid();
            $rows = [];

            $envelope = [
                'id' => $uuid,
                'event' => $event,
                'occurred_at' => now()->toIso8601String(),
                'source' => 'invoiceninja-billing',
                'company_key' => $company->company_key,
                'data' => $data,
            ];

            foreach ($targets ?: [null => null] as $name => $target) {
                $row = new IntegrationEvent();
                $row->company_id = $company->id;
                $row->uuid = $uuid;
                $row->event = $event;
                $row->target = $name ?: 'none';
                $row->url = $target['url'] ?? null;
                $row->payload = $envelope;
                $row->status = $name ? 'pending' : 'not_configured';
                $row->next_attempt_at = $name ? now() : null;
                $row->subject_type = $subject ? class_basename($subject) : null;
                $row->subject_id = $subject?->getKey();
                $row->save();

                if ($name) {
                    $rows[] = $row->id;
                }
            }

            if ($rows) {
                DB::afterCommit(function () use ($rows) {
                    foreach (IntegrationEvent::query()->whereIn('id', $rows)->get() as $row) {
                        if (self::driverOf($row->target)) {
                            self::deliverDriverSoon($row);
                        } elseif (config('pcfix.integrations.deliver_immediately')) {
                            self::deliver($row);
                        }
                    }
                });
            }
        } catch (\Throwable $e) {
            Log::error('PCFix integration emit failed: ' . $e->getMessage(), ['event' => $event]);
        }
    }

    /**
     * @return array<string, array{label:string, url:string, events:array}>
     */
    public static function targetsFor(string $event): array
    {
        $out = [];

        foreach ((array) config('pcfix.integrations.targets') as $name => $target) {
            if (! self::targetActive($target)) {
                continue;
            }

            foreach ((array) ($target['events'] ?? []) as $pattern) {
                if (fnmatch($pattern, $event)) {
                    $out[$name] = $target;
                    break;
                }
            }
        }

        return $out;
    }

    private static function targetActive(array $target): bool
    {
        return match ($target['driver'] ?? null) {
            'akaunting' => AkauntingSync::enabled(),
            null => ! empty($target['url']),
            default => false,
        };
    }

    public static function driverOf(?string $target): ?string
    {
        return config('pcfix.integrations.targets.' . $target . '.driver');
    }

    private static function maxAttempts(IntegrationEvent $row): int
    {
        return self::driverOf($row->target) === 'akaunting'
            ? max(1, (int) config('pcfix.akaunting.retry_attempts', 5))
            : (int) config('pcfix.integrations.max_attempts', 6);
    }

    /**
     * Akaunting calls can take several requests: in a web request they run after
     * the response has been sent; in the console (scheduler, queue, tests) now.
     */
    private static function deliverDriverSoon(IntegrationEvent $row): void
    {
        if (! config('pcfix.akaunting.deliver_immediately', true)) {
            return; // the pcfix:integrations schedule delivers it
        }

        $id = $row->id;
        $run = function () use ($id) {
            try {
                if ($row = IntegrationEvent::query()->find($id)) {
                    self::deliver($row);
                }
            } catch (\Throwable $e) {
                Log::error('PCFix driver delivery failed: ' . $e->getMessage(), ['row' => $id]);
            }
        };

        app()->runningInConsole() ? $run() : app()->terminating($run);
    }

    public static function sign(string $body): ?string
    {
        $secret = (string) config('pcfix.integrations.secret');

        return $secret !== '' ? 'sha256=' . hash_hmac('sha256', $body, $secret) : null;
    }

    /** Attempt one delivery. Returns true when the target acknowledged it (2xx). */
    public static function deliver(IntegrationEvent $row): bool
    {
        if ($row->status === 'delivered') {
            return true;
        }

        if (self::akauntingDeliveryDisabled($row)) {
            return false;
        }

        if (self::driverOf($row->target)) {
            return self::deliverWithDriver($row);
        }

        if (! $row->url) {
            return false;
        }

        $body = json_encode($row->payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $headers = [
            'Content-Type' => 'application/json',
            'X-PCFix-Event' => $row->event,
            'X-PCFix-Delivery' => $row->uuid . ':' . $row->target,
        ];

        if ($signature = self::sign($body)) {
            $headers['X-PCFix-Signature'] = $signature;
        }

        $row->attempts++;

        try {
            $response = Http::withHeaders($headers)
                ->timeout(max(1, (int) config('pcfix.integrations.timeout')))
                ->withBody($body, 'application/json')
                ->post($row->url);

            $row->response_code = $response->status();

            if ($response->successful()) {
                $row->status = 'delivered';
                $row->delivered_at = now();
                $row->next_attempt_at = null;
                $row->last_error = null;
                $row->save();

                return true;
            }

            $row->last_error = 'HTTP ' . $response->status() . ': ' . mb_substr((string) $response->body(), 0, 500);
        } catch (\Throwable $e) {
            $row->last_error = mb_substr($e->getMessage(), 0, 500);
        }

        return self::scheduleRetry($row, true);
    }

    private static function deliverWithDriver(IntegrationEvent $row): bool
    {
        $row->attempts++;

        try {
            AkauntingSync::make()->deliver($row);

            $row->status = 'delivered';
            $row->delivered_at = now();
            $row->next_attempt_at = null;
            $row->last_error = null;
            $row->response_code = null;
            $row->save();

            return true;
        } catch (AkauntingException $e) {
            $row->last_error = mb_substr($e->getMessage(), 0, 1000);
            $row->response_code = $e->status;

            return self::scheduleRetry($row, $e->retryable);
        } catch (\Throwable $e) {
            // lock timeouts, database hiccups: transient
            $row->last_error = mb_substr($e->getMessage(), 0, 500);

            return self::scheduleRetry($row, true);
        }
    }

    private static function scheduleRetry(IntegrationEvent $row, bool $retryable): bool
    {
        if (! $retryable || $row->attempts >= self::maxAttempts($row)) {
            $row->status = 'failed';
            $row->next_attempt_at = null;
        } else {
            $row->status = 'pending';
            $row->next_attempt_at = now()->addMinutes(self::BACKOFF_MINUTES[min($row->attempts - 1, count(self::BACKOFF_MINUTES) - 1)]);
        }

        $row->save();

        return false;
    }

    /** Deliver every pending row whose retry time has come. Returns [delivered, failed]. */
    public static function deliverDue(int $limit = 200): array
    {
        $ok = 0;
        $bad = 0;

        $query = IntegrationEvent::query()
            ->where('status', 'pending')
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()));

        if (! AkauntingSync::enabled()) {
            $query->where('target', '!=', 'akaunting');
        }

        $query->orderBy('id')
            ->limit($limit)
            ->get()
            ->each(function (IntegrationEvent $row) use (&$ok, &$bad) {
                self::deliver($row) ? $ok++ : $bad++;
            });

        return [$ok, $bad];
    }

    /** Manual retry from the console: reset a failed row and try again now. */
    public static function retry(IntegrationEvent $row): bool
    {
        if ($row->status === 'delivered') {
            return true;
        }

        if (self::akauntingDeliveryDisabled($row)) {
            return false;
        }

        if (! $row->url && ! self::driverOf($row->target)) {
            return false; // no target was configured when the event happened
        }

        $row->status = 'pending';
        $row->attempts = 0;
        $row->next_attempt_at = now();
        $row->save();

        return self::deliver($row);
    }

    private static function akauntingDeliveryDisabled(IntegrationEvent $row): bool
    {
        return self::driverOf($row->target) === 'akaunting' && ! AkauntingSync::enabled();
    }
}
