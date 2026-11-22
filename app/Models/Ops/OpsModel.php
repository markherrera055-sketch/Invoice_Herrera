<?php

/**
 * PCFix Hub operations module.
 */

namespace App\Models\Ops;

use App\Utils\Traits\MakesHash;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Base model for PCFix operations entities.
 *
 * Every lookup coming from user input must go through forCompanyOrFail() so
 * a record can never be resolved outside the current company (IDOR guard).
 */
abstract class OpsModel extends Model
{
    use MakesHash;

    protected $guarded = ['id', 'company_id'];

    public function getHashedIdAttribute(): string
    {
        return $this->encodePrimaryKey($this->id);
    }

    public function scopeForCompany(Builder $query, int $company_id): Builder
    {
        return $query->where($this->getTable() . '.company_id', $company_id);
    }

    /**
     * Resolve a hashed id within a company or abort with 404.
     */
    public static function forCompanyOrFail(int $company_id, ?string $hashed_id): static
    {
        $instance = new static();
        $id = $hashed_id ? $instance->decodePrimaryKey($hashed_id, true) : null;

        $record = is_numeric($id) ? static::query()->forCompany($company_id)->whereKey((int) $id)->first() : null;

        // 404 for web and API alike (Invoice Ninja renders ModelNotFoundException as 400 for JSON).
        abort_unless($record, 404, class_basename(static::class) . ' not found.');

        return $record;
    }

    public function company(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Company::class);
    }
}
