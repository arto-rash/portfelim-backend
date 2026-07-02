<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'school', 'role', 'organization', 'password', 'credits', 'is_admin'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    public const ROLE_TEACHER = 'teacher';

    public const ROLE_HIRER = 'hirer';

    public const ROLE_STUDENT = 'student';

    public const ROLES = [self::ROLE_TEACHER, self::ROLE_HIRER, self::ROLE_STUDENT];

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

    public function isHirer(): bool
    {
        return $this->role === self::ROLE_HIRER;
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
        ];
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

    public function lessons(): HasMany
    {
        return $this->hasMany(Lesson::class);
    }

    /**
     * Atomically deduct credits and log the transaction.
     */
    public function spendCredits(int $amount, string $description): void
    {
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
     */
    public function grantCredits(int $amount, string $description = 'Credit top-up'): void
    {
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
