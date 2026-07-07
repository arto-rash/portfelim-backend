<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'user_id', 'organization_id', 'title', 'subject', 'description', 'location',
    'employment_type', 'salary', 'status', 'expires_at',
])]
class JobPost extends Model
{
    public const STATUS_OPEN = 'open';

    public const STATUS_CLOSED = 'closed';

    public const EMPLOYMENT_TYPES = ['full_time', 'part_time', 'contract', 'tutoring'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** Display label: org entity first, legacy free-text string as fallback. */
    public function organizationLabel(): string
    {
        return $this->organization?->name
            ?? $this->user->organization
            ?? $this->user->name;
    }

    public function applications(): HasMany
    {
        return $this->hasMany(JobApplication::class);
    }

    /** Accepting applications: open and not past its expiry. */
    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN
            && ($this->expires_at === null || $this->expires_at->isFuture());
    }
}
