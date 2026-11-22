<?php

namespace App\Models\Ops;

use App\Models\ClientContact;
use App\Models\Quote;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A quotation issued for a billing job, including the formal approval record
 * (who decided, when, through which channel, from which IP, with what notes).
 *
 * kind: initial | additional (additional repairs, linked to the parent quote)
 */
class JobQuote extends OpsModel
{
    protected $table = 'ops_job_quotes';

    protected $casts = ['decided_at' => 'datetime'];

    public function billingJob(): BelongsTo
    {
        return $this->belongsTo(BillingJob::class);
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class)->withTrashed();
    }

    public function parentQuote(): BelongsTo
    {
        return $this->belongsTo(Quote::class, 'parent_quote_id')->withTrashed();
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(QuoteTemplate::class, 'template_id')->withTrashed();
    }

    public function decidedByContact(): BelongsTo
    {
        return $this->belongsTo(ClientContact::class, 'decided_by_contact_id')->withTrashed();
    }

    public function decidedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id')->withTrashed();
    }

    public function decidedByLabel(): string
    {
        if ($this->decidedByContact) {
            return trim($this->decidedByContact->first_name . ' ' . $this->decidedByContact->last_name) ?: (string) $this->decidedByContact->email;
        }

        return $this->decidedByUser?->present()->name() ?? '-';
    }
}
