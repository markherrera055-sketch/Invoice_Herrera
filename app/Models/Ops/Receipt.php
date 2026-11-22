<?php

namespace App\Models\Ops;

use App\Models\Client;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Official receipt issued automatically for a payment (one per payment,
 * sequential number per company, e.g. OR-2026-00001).
 */
class Receipt extends OpsModel
{
    protected $table = 'ops_receipts';

    protected $casts = [
        'issued_at' => 'datetime',
        'emailed_at' => 'datetime',
        'amount' => 'float',
    ];

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class)->withTrashed();
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class)->withTrashed();
    }
}
