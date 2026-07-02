<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['job_post_id', 'user_id', 'cover_message', 'status'])]
class JobApplication extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUSES = ['pending', 'reviewed', 'accepted', 'rejected'];

    public function jobPost(): BelongsTo
    {
        return $this->belongsTo(JobPost::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
