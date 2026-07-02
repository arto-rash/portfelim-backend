<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['title', 'issuer', 'issued_on', 'file_path', 'original_name'])]
class Certificate extends Model
{
    protected function casts(): array
    {
        return [
            'issued_on' => 'date',
        ];
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(TeacherProfile::class, 'teacher_profile_id');
    }
}
