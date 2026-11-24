<?php

namespace App\Models\Ops;

/**
 * Sync state of one Invoice Ninja record in Akaunting (remote id mapping,
 * fingerprint of the last accepted payload, status, last error).
 */
class AkauntingLink extends OpsModel
{
    protected $table = 'ops_akaunting_links';

    protected $casts = [
        'last_attempt_at' => 'datetime',
        'synced_at' => 'datetime',
        'remote_id' => 'integer',
        'details' => 'array',
    ];

    /** Statuses that stop automatic syncing until someone retries from the console. */
    public const HOLD = ['needs_review', 'mismatch'];

    public function onHold(): bool
    {
        return in_array($this->status, self::HOLD, true);
    }

    public static function for(int $company_id, string $entity, string $local_key, ?int $local_id = null): self
    {
        $link = static::query()->forCompany($company_id)->where('entity', $entity)->where('local_key', $local_key)->first();

        if (! $link) {
            $link = new static();
            $link->company_id = $company_id;
            $link->entity = $entity;
            $link->local_key = $local_key;
            $link->status = 'pending';
        }

        $link->local_id = $local_id ?? $link->local_id;

        return $link;
    }
}
