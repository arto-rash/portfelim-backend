<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Moves the two free-text columns onto the new structured ones, then drops them.
 *
 * `subjects` was a JSON array of arbitrary strings and `location` a single
 * string like "Bakı, Azərbaycan". Both are mapped through the legacy maps in
 * config/teaching.php; anything that doesn't match a canonical slug is dropped
 * rather than guessed at, because a wrong subject is worse than a missing one
 * (the teacher can re-pick from a list, and the publish guard now requires at
 * least one subject anyway).
 */
return new class extends Migration
{
    public function up(): void
    {
        $subjectMap = config('teaching.legacy_subject_map', []);
        $cityMap = config('teaching.legacy_city_map', []);

        DB::table('teacher_profiles')
            ->select('id', 'subjects', 'location')
            ->orderBy('id')
            ->chunkById(200, function ($profiles) use ($subjectMap, $cityMap) {
                foreach ($profiles as $profile) {
                    $this->migrateSubjects($profile, $subjectMap);
                    $this->migrateCity($profile, $cityMap);
                }
            });

        Schema::table('teacher_profiles', function (Blueprint $table) {
            $table->dropColumn(['subjects', 'location']);
        });
    }

    private function migrateSubjects(object $profile, array $map): void
    {
        $decoded = json_decode((string) ($profile->subjects ?? ''), true);
        if (! is_array($decoded)) {
            return;
        }

        $slugs = [];
        foreach ($decoded as $raw) {
            if (! is_string($raw)) {
                continue;
            }
            $key = mb_strtolower(trim($raw));
            if (isset($map[$key])) {
                $slugs[$map[$key]] = true;
            }
        }

        foreach (array_keys($slugs) as $slug) {
            DB::table('teacher_profile_subject')->insertOrIgnore([
                'teacher_profile_id' => $profile->id,
                'subject' => $slug,
            ]);
        }
    }

    private function migrateCity(object $profile, array $map): void
    {
        $location = mb_strtolower(trim((string) ($profile->location ?? '')));
        if ($location === '') {
            return;
        }

        // Substring match so "Bakı, Azərbaycan" and "Baku" both resolve.
        foreach ($map as $needle => $slug) {
            if (str_contains($location, $needle)) {
                DB::table('teacher_profiles')->where('id', $profile->id)->update(['city' => $slug]);

                return;
            }
        }
    }

    public function down(): void
    {
        // The columns come back empty: the structured data is richer than the
        // strings it replaced, so there is nothing faithful to write into them.
        Schema::table('teacher_profiles', function (Blueprint $table) {
            $table->text('subjects')->nullable()->after('bio');
            $table->string('location')->nullable()->after('subjects');
        });
    }
};
