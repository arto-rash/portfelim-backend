<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['user_id', 'kind', 'reference', 'credits', 'amount_azn', 'description'])]
class Purchase extends Model
{
    public const KIND_CREDITS = 'credits';

    public const KIND_PREMIUM = 'premium';

    public const KIND_ORG_PLAN = 'org_plan';

    /** A teacher's directory listing window. Free at launch — see ListingService. */
    public const KIND_LISTING = 'listing';

    protected function casts(): array
    {
        return [
            'credits' => 'integer',
            'amount_azn' => 'decimal:2',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
