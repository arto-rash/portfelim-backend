<?php

namespace App\Services;

use App\Models\RosterStudent;
use App\Models\User;

/**
 * Links teacher roster entries to student accounts by (case-insensitive)
 * email match — in both directions: roster entry saved first, or student
 * account registered first.
 */
class RosterLinker
{
    /** Called when a roster entry is created/updated with an email. */
    public static function linkRosterEntry(RosterStudent $entry): void
    {
        if (blank($entry->email)) {
            if ($entry->linked_user_id !== null) {
                $entry->forceFill(['linked_user_id' => null])->save();
            }

            return;
        }

        $student = User::query()
            ->where('role', User::ROLE_STUDENT)
            ->whereRaw('lower(email) = ?', [mb_strtolower($entry->email)])
            ->first();

        if ($entry->linked_user_id !== $student?->id) {
            $entry->forceFill(['linked_user_id' => $student?->id])->save();
        }
    }

    /** Called when a student account registers: claim waiting roster rows. */
    public static function linkNewStudent(User $student): void
    {
        if (! $student->isStudent()) {
            return;
        }

        RosterStudent::query()
            ->whereNull('linked_user_id')
            ->whereRaw('lower(email) = ?', [mb_strtolower($student->email)])
            ->update(['linked_user_id' => $student->id]);
    }
}
