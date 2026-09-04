<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One raw analytics event (a page view or a named custom event).
 *
 * Append-only and never updated, so there are no Eloquent timestamps:
 * `occurred_at` is the instant (UTC) and `day` the reporting-zone calendar
 * day it was bucketed into at ingest.
 */
#[Fillable([
    'site', 'event', 'path', 'referrer_host',
    'utm_source', 'utm_medium', 'utm_campaign',
    'visitor_hash', 'session_id', 'user_id',
    'device', 'browser', 'os', 'country', 'region', 'city', 'language',
    'screen_width', 'props', 'day', 'occurred_at',
])]
class AnalyticsEvent extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'props' => 'array',
            'occurred_at' => 'datetime',
            'day' => 'date:Y-m-d',
            'screen_width' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
