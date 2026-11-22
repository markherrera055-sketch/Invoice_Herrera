<?php

namespace App\Models\Ops;

use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Standardized quotation template: a named bundle of Invoice Ninja line items
 * (labor, parts, fees) used to prepare consistent quotations.
 *
 * lines: [{product_key, notes, cost, quantity, type_id}]
 */
class QuoteTemplate extends OpsModel
{
    use SoftDeletes;

    protected $table = 'ops_quote_templates';

    protected $casts = [
        'lines' => 'array',
        'is_active' => 'boolean',
        'valid_days' => 'integer',
    ];

    public function total(): float
    {
        return round(collect($this->lines ?? [])->sum(fn ($l) => (float) ($l['cost'] ?? 0) * (float) ($l['quantity'] ?? 0)), 2);
    }
}
