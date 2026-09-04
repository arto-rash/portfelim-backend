<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * The random salt behind visitor hashes for one rotation period.
 *
 * Keyed by the period (`2026-09` monthly, `2026-09-04` daily) rather than an
 * id so that concurrent first requests of a new period race on the primary
 * key instead of creating two salts. Rows for past periods are deleted by
 * `analytics:prune`, which is what makes old hashes unlinkable.
 */
#[Fillable(['period_key', 'salt', 'created_at'])]
class AnalyticsSalt extends Model
{
    protected $primaryKey = 'period_key';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }
}
