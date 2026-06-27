<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'password', 'credits'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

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
