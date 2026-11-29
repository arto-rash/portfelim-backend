<?php

namespace App\Models;

use App\Services\ListingService;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

#[Fillable([
    'user_id', 'slug', 'headline', 'bio', 'city', 'district',
    'avatar_path', 'cv_path', 'cv_original_name', 'is_public',
    'premium_until', 'listing_until',
    'phone', 'whatsapp', 'telegram', 'contact_email',
    'instagram', 'facebook', 'linkedin',
])]
class TeacherProfile extends Model
{
    /** Contact channels, in the order the profile shows them. */
    public const CONTACT_FIELDS = [
        'phone', 'whatsapp', 'telegram', 'contact_email',
        'instagram', 'facebook', 'linkedin',
    ];

    protected $appends = ['is_premium'];

    /**
     * Contact details are never serialised with the profile — they are served
     * only by the throttled reveal endpoint, so a stray ->toJson() can't leak
     * a phone number into crawled HTML.
     */
    protected $hidden = self::CONTACT_FIELDS;

    protected function casts(): array
    {
        return [
            'is_public' => 'boolean',
            'premium_until' => 'datetime',
            'listing_until' => 'datetime',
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

    /** Whether the paid listing window is open. Free at launch, so publishing grants it. */
    /**
     * Why this profile cannot be public, keyed by the form field to fix; empty
     * when it can. A published profile has to be usable by someone looking for
     * a teacher: something to read, at least one subject and grade, a way to
     * be contacted, and a price for at least one mode of teaching. An
     * in-person mode is meaningless without a city.
     *
     * @return array<string, list<string>>
     */
    public function publishErrors(): array
    {
        $errors = [];

        if (blank($this->headline) && blank($this->bio)) {
            $errors['is_public'][] = trans('profile.publish_empty');
        }
        // Either number will do: many teachers would rather be reached on WhatsApp.
        if (blank($this->phone) && blank($this->whatsapp)) {
            $errors['phone'][] = trans('profile.publish_needs_phone');
        }
        if ($this->subjectRows->isEmpty()) {
            $errors['subjects'][] = trans('profile.publish_needs_subject');
        }
        if ($this->gradeRows->isEmpty()) {
            $errors['grades'][] = trans('profile.publish_needs_grade');
        }
        if ($this->rates->isEmpty()) {
            $errors['rates'][] = trans('profile.publish_needs_rate');
        }

        $inPerson = array_intersect(
            $this->rates->pluck('mode')->all(),
            config('teaching.in_person_modes', []),
        );
        if ($inPerson !== [] && blank($this->city)) {
            $errors['city'][] = trans('profile.publish_needs_city');
        }

        return $errors;
    }

    /**
     * A headline made from the subjects ("Riyaziyyat və Fizika müəllimi"), for
     * a teacher who left "about you" empty: writing about yourself is where
     * people stop, and it should never be what keeps a profile hidden. Null
     * without subjects. In Azerbaijani, the language of the public pages.
     */
    public function defaultHeadline(): ?string
    {
        $order = array_flip((array) config('teaching.subjects'));
        $labels = $this->subjectRows->pluck('subject')
            ->sortBy(fn (string $slug) => $order[$slug] ?? PHP_INT_MAX)
            ->map(fn (string $slug) => trans('teaching.subjects.'.$slug, [], 'az') !== 'teaching.subjects.'.$slug
                ? trans('teaching.subjects.'.$slug, [], 'az')
                : (CustomSubject::where('slug', $slug)->value('label') ?? null))
            ->filter()
            ->reject(fn (string $label) => $label === trans('teaching.subjects.imtahana-hazirliq', [], 'az'))
            ->take(2)
            ->values();

        return $labels->isEmpty() ? null : $labels->implode(' və ').' müəllimi';
    }

    /**
     * What still keeps the profile hidden (publishErrors keys), not counting
     * "about you" when a headline can be made for it.
     *
     * @return list<string>
     */
    public function stillMissing(): array
    {
        $errors = $this->publishErrors();
        if (isset($errors['is_public']) && $this->defaultHeadline() !== null) {
            unset($errors['is_public']);
        }

        return array_keys($errors);
    }

    /** Free listing has no end; a paid one lasts until `listing_until`. */
    public function isListed(): bool
    {
        if (ListingService::isFree()) {
            return true;
        }

        return $this->listing_until?->isFuture() ?? false;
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

    public function rates(): HasMany
    {
        return $this->hasMany(TeacherRate::class)->orderBy('price_azn');
    }

    /** Subject slugs from config('teaching.subjects'). */
    public function subjectSlugs(): array
    {
        return $this->subjectRows()->pluck('subject')->all();
    }

    /** Grade slugs from config('teaching.grades'). */
    public function gradeSlugs(): array
    {
        return self::sortedGrades($this->gradeRows()->pluck('grade')->all());
    }

    /**
     * Grades in school order (məktəbəqədər, 1 … 11, universitet), not the
     * order the teacher happened to tick them in.
     *
     * @param  array<int, string>  $grades
     * @return array<int, string>
     */
    public static function sortedGrades(array $grades): array
    {
        $order = array_flip(config('teaching.grades', []));
        usort($grades, fn ($a, $b) => ($order[$a] ?? PHP_INT_MAX) <=> ($order[$b] ?? PHP_INT_MAX));

        return array_values($grades);
    }

    /** Language slugs from config('teaching.languages') — the medium of instruction. */
    public function languageSlugs(): array
    {
        return $this->languageRows()->pluck('language')->all();
    }

    /** Daypart slugs from config('teaching.dayparts'). Empty means "not stated". */
    public function daypartSlugs(): array
    {
        return $this->daypartRows()->pluck('daypart')->all();
    }

    /** Program slugs from config('teaching.program_groups'). Empty means "not stated". */
    public function programSlugs(): array
    {
        return $this->programRows()->pluck('program')->all();
    }

    public function subjectRows(): HasMany
    {
        return $this->hasMany(TeacherProfileSubject::class);
    }

    public function gradeRows(): HasMany
    {
        return $this->hasMany(TeacherProfileGrade::class);
    }

    public function languageRows(): HasMany
    {
        return $this->hasMany(TeacherProfileLanguage::class);
    }

    public function daypartRows(): HasMany
    {
        return $this->hasMany(TeacherProfileDaypart::class);
    }

    public function programRows(): HasMany
    {
        return $this->hasMany(TeacherProfileProgram::class);
    }

    /**
     * Cheapest rate across the modes on offer, or null when none are set.
     * Hourly equivalent, not the raw figure — "from" numbers exist to be
     * compared, and raw numbers in different units cannot be.
     */
    public function minPrice(): ?string
    {
        $min = $this->rates->min('hourly_azn');

        return $min === null ? null : (string) $min;
    }

    /** Which contact channels are filled in — booleans only, never the values. */
    public function contactFlags(): array
    {
        $flags = [];
        foreach (self::CONTACT_FIELDS as $field) {
            $flags['has_'.$field] = filled($this->{$field});
        }

        return $flags;
    }

    /**
     * Unique URL slug from the user's name; falls back to teacher-{id} when
     * the name transliterates to nothing (e.g. non-Latin scripts).
     */
    public static function generateSlug(User $user, ?int $exceptProfileId = null): string
    {
        $base = Str::slug($user->name) ?: 'teacher-'.$user->id;

        // Taken = another profile's current link, or another profile's old
        // one (which still redirects there). Our own old links are free.
        $taken = fn (string $s) => static::where('slug', $s)
            ->when($exceptProfileId, fn ($q) => $q->whereKeyNot($exceptProfileId))
            ->exists()
            || DB::table('teacher_profile_old_slugs')->where('slug', $s)
                ->when($exceptProfileId, fn ($q) => $q->where('teacher_profile_id', '!=', $exceptProfileId))
                ->exists();

        $slug = $base;
        for ($i = 2; $taken($slug); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }

    /** By current link, or by an old one from before a name change. */
    public static function findBySlugOrFail(string $slug): self
    {
        $profile = static::where('slug', $slug)->first();
        if ($profile) {
            return $profile;
        }

        $id = DB::table('teacher_profile_old_slugs')->where('slug', $slug)->value('teacher_profile_id');

        return static::findOrFail($id ?? 0);
    }

    /**
     * After the owner's name changes: the link follows the new name, and the
     * old link is kept so pages already shared still open (they redirect).
     */
    public function syncSlugToName(User $user): void
    {
        $new = static::generateSlug($user, $this->id);
        if ($new === $this->slug) {
            return;
        }

        DB::transaction(function () use ($new) {
            DB::table('teacher_profile_old_slugs')->where('slug', $new)->delete();
            DB::table('teacher_profile_old_slugs')->insertOrIgnore([
                'teacher_profile_id' => $this->id,
                'slug' => $this->slug,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->slug = $new;
            $this->save();
        });
    }
}
