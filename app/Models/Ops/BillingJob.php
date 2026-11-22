<?php

namespace App\Models\Ops;

use App\Models\Client;
use App\Models\Invoice;
use App\Models\Quote;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Billing account of one service job owned by another PCFix system
 * (external_system + external_reference). Links that job to its Invoice Ninja
 * quotations, invoice and payments.
 *
 * The status is derived from the quotes and the invoice (see BillingJobService::refreshStatus):
 *   open -> awaiting_approval -> approved -> invoiced -> paid, or declined / cancelled.
 */
class BillingJob extends OpsModel
{
    use SoftDeletes;

    public const STATUSES = [
        'open' => 'Open',
        'awaiting_approval' => 'Awaiting Approval',
        'approved' => 'Approved',
        'declined' => 'Declined',
        'invoiced' => 'Invoiced',
        'paid' => 'Paid',
        'cancelled' => 'Cancelled',
    ];

    protected $table = 'ops_billing_jobs';

    protected $casts = [
        'completed_at' => 'datetime',
        'invoiced_at' => 'datetime',
        'paid_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class)->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class)->withTrashed();
    }

    public function jobQuotes(): HasMany
    {
        return $this->hasMany(JobQuote::class)->orderBy('id');
    }

    /** Invoice Ninja quotes linked to this job, oldest first. */
    public function quotes()
    {
        $ids = $this->jobQuotes()->pluck('quote_id');

        return Quote::withTrashed()->whereIn('id', $ids)->orderBy('id')->get();
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? ucfirst((string) $this->status);
    }

    public function isClosed(): bool
    {
        return in_array($this->status, ['invoiced', 'paid', 'cancelled'], true);
    }
}
