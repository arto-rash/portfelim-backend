<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['support_thread_id', 'from_admin', 'body', 'read_by_admin_at', 'read_by_user_at', 'created_at'])]
class SupportMessage extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'from_admin' => 'boolean',
            'read_by_admin_at' => 'datetime',
            'read_by_user_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function thread(): BelongsTo
    {
        return $this->belongsTo(SupportThread::class, 'support_thread_id');
    }
}
