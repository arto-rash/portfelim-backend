<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[Fillable([
    'user_id', 'organization_id', 'title', 'kind', 'language', 'instructions',
    'content', 'status', 'credits_spent', 'model_used', 'error_message',
])]
class Material extends Model
{
    public const KINDS = ['lesson_plan', 'worksheet', 'notes'];

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function documents(): BelongsToMany
    {
        // Explicit pivot name — Laravel's alphabetical default would be
        // document_material and error with "no such table".
        return $this->belongsToMany(Document::class, 'material_document');
    }

    /** Classes this material is shared to (students there can read it). */
    public function classrooms(): BelongsToMany
    {
        return $this->belongsToMany(Classroom::class, 'classroom_material');
    }
}
