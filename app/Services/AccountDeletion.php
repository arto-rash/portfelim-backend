<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\User;
use App\Notifications\AccountDeleted;
use App\Notifications\AccountDeletionScheduled;
use App\Notifications\UserLeft;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Closing an account, in two steps.
 *
 * schedule(): the account closes at once — every session signed out, the
 * public profile gone from the directory, sign-in refused to nothing but the
 * owner — and is purged after GRACE_DAYS. Signing in before then cancels it
 * (AuthController), so a mistake, or someone at an unlocked laptop, can be
 * undone. The owner is emailed both ways.
 *
 * purge(): the account and everything it made, for good. Most of it goes with
 * the user row through the foreign keys (exams, quizzes and their answers,
 * classes, materials, the profile…); what the keys cannot reach is done here:
 * files on disk, tokens, sessions, password resets. Kept, unlinked from the
 * person: payment records, which accounting law requires, and a student's
 * answers in other teachers' gradebooks, which are those teachers' records.
 */
final class AccountDeletion
{
    public const GRACE_DAYS = 14;

    public static function purgeAt(User $user): ?Carbon
    {
        return $user->deletion_requested_at?->copy()->addDays(self::GRACE_DAYS);
    }

    /**
     * Organizations the user owns that other people belong to. Deleting the
     * owner would delete the organization from under them, so these must be
     * handed over first.
     *
     * @return Collection<int, Organization>
     */
    public static function blockingOrganizations(User $user): Collection
    {
        return Organization::where('owner_id', $user->id)
            ->whereHas('activeMembers', fn ($q) => $q->where('users.id', '!=', $user->id))
            ->get(['id', 'name']);
    }

    public static function schedule(User $user): void
    {
        $user->forceFill(['deletion_requested_at' => now()])->save();
        $user->tokens()->delete();
        DB::table('sessions')->where('user_id', $user->id)->delete();

        $purgeAt = self::purgeAt($user);
        self::mail($user->email, new AccountDeletionScheduled($user->name, $purgeAt));
        self::notifyTeam(new UserLeft($user->id, $user->name, $user->email, $purgeAt));
    }

    /** Signing back in during the grace period. */
    public static function cancel(User $user): void
    {
        $user->forceFill(['deletion_requested_at' => null])->save();
    }

    /**
     * Delete the account for good. $notify mails the owner that it is done
     * (not when an admin deletes someone).
     */
    public static function purge(User $user, bool $notify = true): void
    {
        $id = $user->id;
        $name = $user->name;
        $email = $user->email;

        $doomedOrgs = DB::transaction(function () use ($user, $id, $email) {
            $doomed = [];
            foreach (Organization::where('owner_id', $id)->get() as $org) {
                // Someone joined during the grace period: the organization is
                // theirs now, rather than deleted from under them.
                $heir = $org->activeMembers()
                    ->where('users.id', '!=', $id)
                    ->orderByRaw("case when organization_members.org_role = 'admin' then 0 else 1 end")
                    ->orderBy('organization_members.created_at')
                    ->first();
                if ($heir) {
                    $org->forceFill(['owner_id' => $heir->id])->save();
                    $org->members()->updateExistingPivot($heir->id, ['org_role' => 'admin']);
                } else {
                    $doomed[] = $org->id;
                }
            }

            $user->tokens()->delete();
            DB::table('sessions')->where('user_id', $id)->delete();
            DB::table('password_reset_tokens')->where('email', $email)->delete();
            $user->delete();

            return $doomed;
        });

        // Files last, once the rows are gone: a failure here leaves files
        // nobody can reach, never rows pointing at missing files.
        $disk = Storage::disk('local');
        $directories = ["profiles/{$id}", "documents/{$id}", ...array_map(fn ($org) => "orgs/{$org}", $doomedOrgs)];
        foreach ($directories as $directory) {
            try {
                $disk->deleteDirectory($directory);
            } catch (Throwable $e) {
                Log::error('account purge: could not delete files', ['user' => $id, 'directory' => $directory, 'error' => $e->getMessage()]);
            }
        }

        if ($notify) {
            self::mail($email, new AccountDeleted($name));
        }
    }

    /** Mail to an address rather than a user, so it survives the row. */
    private static function mail(string $email, object $notification): void
    {
        try {
            Notification::route('mail', $email)->notify($notification->locale('az'));
        } catch (Throwable $e) {
            report($e);
        }
    }

    private static function notifyTeam(object $notification): void
    {
        $to = array_values(array_filter((array) config('services.admin.signup_notify_emails')));
        if ($to === []) {
            return;
        }
        try {
            Notification::route('mail', $to)->notify($notification->locale('az'));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
