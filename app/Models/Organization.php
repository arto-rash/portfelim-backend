<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

#[Fillable([
    'owner_id', 'name', 'slug', 'about', 'location', 'website',
    'logo_path', 'invite_code', 'plan', 'plan_until',
])]
class Organization extends Model
{
    use HasFactory;

    public const ROLE_ADMIN = 'admin';

    public const ROLE_TEACHER = 'teacher';

    public const PLAN_TRIAL = 'trial';

    public const PLAN_ACTIVE = 'active';

    // Membership lifecycle: join request -> approved -> (optionally) suspended.
    public const MEMBER_PENDING = 'pending';

    public const MEMBER_ACTIVE = 'active';

    public const MEMBER_SUSPENDED = 'suspended';

    protected function casts(): array
    {
        return [
            'plan_until' => 'datetime',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'organization_members')
            ->withPivot(['org_role', 'status'])
            ->withTimestamps();
    }

    /** Members who actually belong (not pending requests, not suspended). */
    public function activeMembers(): BelongsToMany
    {
        return $this->members()->wherePivot('status', self::MEMBER_ACTIVE);
    }

    public function jobPosts(): HasMany
    {
        return $this->hasMany(JobPost::class);
    }

    /** Trial or paid period still running ("expired" is derived, never stored). */
    public function isPlanActive(): bool
    {
        return $this->plan_until?->isFuture() ?? false;
    }

    public function isAdmin(User $user): bool
    {
        return $this->activeMembers()
            ->wherePivot('org_role', self::ROLE_ADMIN)
            ->whereKey($user->id)
            ->exists();
    }

    public function isMember(User $user): bool
    {
        return $this->activeMembers()->whereKey($user->id)->exists();
    }

    /** The raw membership row for a user, whatever its status (null = none). */
    public function membershipOf(User $user): ?object
    {
        return $this->members()->whereKey($user->id)->first()?->pivot;
    }

    /**
     * Unique URL slug from the organization name; falls back to qurum-{n}
     * when the name transliterates to nothing (e.g. non-Latin scripts).
     */
    public static function generateSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'qurum-'.((int) static::max('id') + 1);

        $slug = $base;
        for ($i = 2; static::where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }

    /** Unambiguous alphabet (no 0/O/1/I) — same convention as quiz codes. */
    public static function generateInviteCode(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

        do {
            $code = '';
            for ($i = 0; $i < 10; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
        } while (static::where('invite_code', $code)->exists());

        return $code;
    }

    public function regenerateInviteCode(): void
    {
        $this->update(['invite_code' => static::generateInviteCode()]);
    }
}
