<?php

namespace App\Services;

use App\Models\User;
use App\Notifications\FoundingMemberWelcome;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Hands out founding-teacher numbers, 1 to config('founding.limit').
 *
 * No lock table: the next number is max + 1, and the unique index on
 * users.founding_member_no rejects the loser when two teachers publish at
 * once. The loser simply tries again with the next number, so a race costs a
 * retry, never a duplicate or a 26th spot.
 */
class FoundingMembers
{
    /** Send the welcome mail once; a second call for the same teacher does nothing. */
    public static function welcome(User $user): bool
    {
        if (! $user->founding_member_no || $user->founding_welcomed_at) {
            return false;
        }

        $user->notify(new FoundingMemberWelcome);
        $user->forceFill(['founding_welcomed_at' => now()])->saveQuietly();

        return true;
    }

    /** @return array{limit: int, taken: int, left: int} */
    public static function spots(): array
    {
        $limit = (int) config('founding.limit', 25);
        $taken = User::whereNotNull('founding_member_no')->count();

        return ['limit' => $limit, 'taken' => $taken, 'left' => max(0, $limit - $taken)];
    }

    public static function eligible(User $user): bool
    {
        return $user->isTeacher()
            && ! $user->is_admin
            && ! $user->isDeactivated()
            && ! in_array($user->id, config('founding.excluded_user_ids', []), true);
    }

    /**
     * Give the user the next number if they qualify and one is left.
     *
     * Returns the number they hold afterwards (existing or new), or null.
     * Sends the welcome mail only for a number claimed by this call, so it
     * is safe to call on every publish.
     */
    public static function claim(User $user, bool $notify = true): ?int
    {
        if ($user->founding_member_no) {
            return $user->founding_member_no;
        }
        if (! self::eligible($user)) {
            return null;
        }

        $limit = (int) config('founding.limit', 25);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $next = (int) User::max('founding_member_no') + 1;
            if ($next > $limit) {
                return null;
            }

            try {
                $claimed = DB::table('users')
                    ->where('id', $user->id)
                    ->whereNull('founding_member_no')
                    ->update(['founding_member_no' => $next, 'founding_member_at' => now()]);
            } catch (UniqueConstraintViolationException) {
                continue; // someone took $next a moment ago — try the one after
            }

            $user->refresh();
            if ($claimed === 1) {
                Cache::forget('founding:spots');
                if ($notify) {
                    self::welcome($user);
                }
            }

            return $user->founding_member_no;
        }

        return null;
    }
}
