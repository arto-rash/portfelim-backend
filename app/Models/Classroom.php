<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[Fillable(['user_id', 'name', 'subject', 'join_code'])]
class Classroom extends Model
{
    /** The teacher who owns the class. */
    public function teacher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** Class members are roster entries (account link via linked_user_id). */
    public function students(): BelongsToMany
    {
        return $this->belongsToMany(RosterStudent::class, 'classroom_student')
            ->withTimestamps();
    }

    /** Is this logged-in student a member (via a linked roster entry)? */
    public function hasStudentUser(User $user): bool
    {
        return $this->students()->where('linked_user_id', $user->id)->exists();
    }

    /** Unambiguous alphabet (no 0/O/1/I) — same convention as quiz codes. */
    public static function generateJoinCode(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

        do {
            $code = '';
            for ($i = 0; $i < 7; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
        } while (static::where('join_code', $code)->exists());

        return $code;
    }
}
