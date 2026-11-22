<?php

namespace App\Models\Ops;

/**
 * Outbox row: one billing event for one target system, with delivery state.
 */
class IntegrationEvent extends OpsModel
{
    protected $table = 'ops_integration_events';

    protected $casts = [
        'payload' => 'array',
        'next_attempt_at' => 'datetime',
        'delivered_at' => 'datetime',
    ];
}
