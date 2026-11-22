<?php

namespace App\Listeners\Ops;

use App\Libraries\MultiDB;
use App\Services\Ops\BillingJobService;
use Illuminate\Support\Facades\Log;

/**
 * Bridges Invoice Ninja's native quote approval / rejection (client portal, or
 * staff "mark approved" in the admin app) into the billing job approval record.
 *
 * Runs synchronously and never throws back into Invoice Ninja's quote flow.
 */
class QuoteDecisionListener
{
    public function approved($event): void
    {
        $this->decide($event, 'approved');
    }

    public function rejected($event): void
    {
        $this->decide($event, 'rejected', (string) ($event->notes ?? ''));
    }

    private function decide($event, string $decision, ?string $notes = null): void
    {
        try {
            MultiDB::setDb($event->company->db);

            $portal = auth()->guard('contact')->check();
            $contact = $portal ? auth()->guard('contact')->user() : null;
            $user_id = $portal ? null : ($event->event_vars['user_id'] ?? null);

            app(BillingJobService::class)->recordDecision(
                $event->quote->fresh(),
                $decision,
                $portal ? 'portal' : 'staff',
                $contact?->id,
                $user_id ? (int) $user_id : null,
                $notes ?: null,
            );
        } catch (\Throwable $e) {
            Log::error('PCFix quote listener failed: ' . $e->getMessage(), ['quote_id' => $event->quote->id ?? null]);
        }
    }
}
