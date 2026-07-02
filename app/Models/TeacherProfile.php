<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

#[Fillable([
    'user_id', 'slug', 'headline', 'bio', 'subjects', 'location',
    'avatar_path', 'cv_path', 'cv_original_name', 'is_public', 'premium_until',
])]
class TeacherProfile extends Model
{
    protected $appends = ['is_premium'];

    protected function casts(): array
    {
        return [
            'subjects' => 'array',
            'is_public' => 'boolean',
            'premium_until' => 'datetime',
        ];
    }

    public function isPremium(): bool
    {
        return $this->premium_until?->isFuture() ?? false;
    }

    public function getIsPremiumAttribute(): bool
    {
        return $this->isPremium();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function certificates(): HasMany
    {
        return $this->hasMany(Certificate::class)->orderByDesc('issued_on');
    }

    public function experiences(): HasMany
    {
        return $this->hasMany(WorkExperience::class)
            ->orderByDesc('is_current')
            ->orderByDesc('start_date');
    }

    /**
     * Unique URL slug from the user's name; falls back to teacher-{id} when
     * the name transliterates to nothing (e.g. non-Latin scripts).
     */
    public static function generateSlug(User $user): string
    {
        $base = Str::slug($user->name) ?: 'teacher-'.$user->id;

        $slug = $base;
        for ($i = 2; static::where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }
}
