<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['slug', 'title', 'excerpt', 'body', 'published_at', 'user_id'])]
class Post extends Model
{
    protected function casts(): array
    {
        return [
            'published_at' => 'datetime',
        ];
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * A unique slug from an (often Azerbaijani) title.
     *
     * The folding lives in CustomSubject because subjects hit the problem
     * first — Str::slug drops ə and ı outright. Reused rather than repeated,
     * so the two cannot drift. Collisions get a numeric suffix instead of an
     * error: two posts may legitimately share a title.
     */
    public static function slugFromTitle(string $title): string
    {
        $base = CustomSubject::slugify($title) ?: 'post';

        $slug = $base;
        for ($n = 2; static::where('slug', $slug)->exists(); $n++) {
            $slug = "{$base}-{$n}";
        }

        return $slug;
    }
}
