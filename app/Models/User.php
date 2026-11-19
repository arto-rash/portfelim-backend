<?php

namespace App\Models;

use App\Notifications\NewUserSignedUp;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'google_id', 'school', 'role', 'organization', 'password', 'credits', 'is_admin', 'referral_code', 'referred_by'])]
#[Hidden(['password', 'remember_token', 'last_ip', 'last_user_agent'])]
class User extends Authenticatable implements HasLocalePreference, MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * Every notification mail renders in Azerbaijani — the product's home
     * language. The user's UI language lives in their browser's localStorage,
     * which the server cannot see at send time, so guessing per user is not
     * an option; one consistent language beats a coin flip.
     */
    /**
     * Tell the founders about every new account. Hooked on the model rather
     * than in the sign-up endpoints so a future way in (a new provider, an
     * admin-made account) cannot forget it. Queued and sent after commit, so
     * sign-up never waits on SMTP and the mail sees the finished account
     * (referrer, Google link) rather than the half-written row.
     */
    protected static function booted(): void
    {
        static::created(function (User $user) {
            $to = config('services.admin.signup_notify_emails', []);
            // One mail per founder, never one mail to all of them: with a shared
            // mail, one address the provider refuses (a past bounce, a broken
            // forward) silently took the others down with it.
            foreach ($to as $address) {
                // Azerbaijani like every other mail: an on-demand address has no
                // user locale, so the footer would otherwise fall back to English.
                Notification::route('mail', $address)->notify((new NewUserSignedUp($user))->locale('az'));
            }
        });
    }

    public function preferredLocale(): string
    {
        return 'az';
    }

    public const ROLE_TEACHER = 'teacher';

    public const ROLE_STAFF = 'staff';

    public const ROLE_STUDENT = 'student';

    public const ROLES = [self::ROLE_TEACHER, self::ROLE_STAFF, self::ROLE_STUDENT];

    /** Referral programme: credits granted per invitee, up to a fixed number of invites. */
    public const REFERRAL_MAX_INVITES = 3;

    public const REFERRAL_CREDITS = 10;

    /**
     * Mirror the DB column default so unsaved/unrefreshed models report a role.
     */
    protected $attributes = [
        'role' => self::ROLE_TEACHER,
    ];

    public function isTeacher(): bool
    {
        return $this->role === self::ROLE_TEACHER;
    }

    public function isStaff(): bool
    {
        return $this->role === self::ROLE_STAFF;
    }

    public function isStudent(): bool
    {
        return $this->role === self::ROLE_STUDENT;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'credits' => 'integer',
            'is_admin' => 'boolean',
            'deactivated_at' => 'datetime',
            'deletion_requested_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'founding_member_at' => 'datetime',
            'founding_welcomed_at' => 'datetime',
        ];
    }

    /**
     * A deactivated account is suspended, not deleted: it cannot sign in, its
     * tokens are revoked and its profile leaves the directory, but every row
     * survives so the decision is one click from being undone.
     */
    /**
     * The people running the site: admins (while their exclusion is on) and
     * the extra accounts listed in analytics.team_user_ids. Their visits are
     * not audience, so analytics leaves them out.
     */
    /** Name prefix of the tokens an admin gets from "log in as this user". */
    public const IMPERSONATION_TOKEN = 'impersonation:';

    /**
     * The admin behind this request when it is a "log in as" session, else
     * null. Read off the token's name, so it needs no extra column.
     */
    public function impersonatorId(): ?int
    {
        $token = $this->currentAccessToken();
        $name = is_object($token) ? (string) ($token->name ?? '') : '';

        return str_starts_with($name, self::IMPERSONATION_TOKEN)
            ? (int) substr($name, strlen(self::IMPERSONATION_TOKEN))
            : null;
    }

    public function isAnalyticsTeam(): bool
    {
        return ($this->is_admin && config('analytics.exclude_admins'))
            || in_array($this->id, config('analytics.team_user_ids', []), true);
    }

    public function isDeactivated(): bool
    {
        // A deletion request closes the account just as a suspension does,
        // until the owner signs back in to cancel it.
        return $this->deactivated_at !== null || $this->deletion_requested_at !== null;
    }

    public function questionSets(): HasMany
    {
        return $this->hasMany(QuestionSet::class);
    }

    public function creditTransactions(): HasMany
    {
        return $this->hasMany(CreditTransaction::class);
    }

    public function quizzes(): HasMany
    {
        return $this->hasMany(Quiz::class);
    }

    public function teacherProfile(): HasOne
    {
        return $this->hasOne(TeacherProfile::class);
    }

    /**
     * The profile slug whose photo stands for this user (the page builds the
     * address), null without a photo. Load teacherProfile first in lists.
     */
    public function avatarSlug(): ?string
    {
        $profile = $this->teacherProfile;

        return $profile && filled($profile->avatar_path) && filled($profile->slug) ? $profile->slug : null;
    }

    public function jobPosts(): HasMany
    {
        return $this->hasMany(JobPost::class);
    }

    public function jobApplications(): HasMany
    {
        return $this->hasMany(JobApplication::class);
    }

    public function rosterStudents(): HasMany
    {
        return $this->hasMany(RosterStudent::class);
    }

    public function classrooms(): HasMany
    {
        return $this->hasMany(Classroom::class);
    }

    public function materials(): HasMany
    {
        return $this->hasMany(Material::class);
    }

    public function lessons(): HasMany
    {
        return $this->hasMany(Lesson::class);
    }

    public function organizations(): BelongsToMany
    {
        return $this->belongsToMany(Organization::class, 'organization_members')
            ->withPivot(['org_role', 'status'])
            ->withTimestamps();
    }

    /** Memberships that actually count (approved, not suspended). */
    public function activeOrganizations(): BelongsToMany
    {
        return $this->organizations()->wherePivot('status', Organization::MEMBER_ACTIVE);
    }

    /** Organizations this user can manage (owner or promoted org admin). */
    public function adminOrganizations(): BelongsToMany
    {
        return $this->activeOrganizations()->wherePivot('org_role', Organization::ROLE_ADMIN);
    }

    /**
     * Attach an `org_memberships` summary (ALL rows, with status, so the UI
     * can show pending/suspended states) for auth payloads (/me, login,
     * register) — the frontend nav needs no extra request. Deliberately NOT
     * in $appends — user lists elsewhere must not pay a query per row.
     */
    public function withOrgMembership(): self
    {
        $memberships = $this->organizations()->get()->map(fn (Organization $org) => [
            'id' => $org->id,
            'name' => $org->name,
            'slug' => $org->slug,
            'org_role' => $org->pivot->org_role,
            'status' => $org->pivot->status,
        ])->values();

        $this->setAttribute('org_memberships', $memberships);
        // Whether "delete my account" asks for the password or a Google sign-in.
        $this->setAttribute('has_password', filled($this->password));
        // Tells the app to mark this browser as the team's, so neither site
        // counts it again (see PageViewTracker's setIgnored). An admin
        // viewing as this user is the team too.
        $impersonator = $this->impersonatorId();
        $this->setAttribute('analytics_ignore', $this->isAnalyticsTeam() || $impersonator !== null);
        $this->setAttribute('impersonated_by', $impersonator !== null
            ? User::query()->select(['id', 'name'])->find($impersonator)?->only(['id', 'name'])
            : null);

        return $this;
    }

    /** Users this user has referred (who signed up with their code). */
    public function referrals(): HasMany
    {
        return $this->hasMany(User::class, 'referred_by');
    }

    /** The user who referred this user, if any. */
    public function referrer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referred_by');
    }

    /** Return this user's share code, generating a unique one on first use. */
    public function ensureReferralCode(): string
    {
        if (! $this->referral_code) {
            do {
                $code = strtoupper(Str::random(8));
            } while (self::where('referral_code', $code)->exists());

            $this->referral_code = $code;
            $this->save();
        }

        return $this->referral_code;
    }

    /**
     * Atomically deduct credits and log the transaction.
     *
     * Charging nothing writes nothing. During the free-usage period every
     * generation costs zero (see App\Support\Credits), and a ledger full of
     * "-0" rows would bury the entries that actually moved a balance.
     */
    public function spendCredits(int $amount, string $description): void
    {
        if ($amount <= 0) {
            return;
        }

        $this->decrement('credits', $amount);
        $this->refresh();

        $this->creditTransactions()->create([
            'amount' => -$amount,
            'type' => CreditTransaction::TYPE_SPEND,
            'description' => $description,
            'balance_after' => $this->credits,
        ]);
    }

    /**
     * Add credits (top-up) and log the transaction.
     *
     * Granting nothing writes nothing — the mirror of spendCredits, and what
     * keeps a refund of a free generation from inventing a transaction.
     */
    public function grantCredits(int $amount, string $description = 'Credit top-up'): void
    {
        if ($amount <= 0) {
            return;
        }

        $this->increment('credits', $amount);
        $this->refresh();

        $this->creditTransactions()->create([
            'amount' => $amount,
            'type' => CreditTransaction::TYPE_TOPUP,
            'description' => $description,
            'balance_after' => $this->credits,
        ]);
    }
}
