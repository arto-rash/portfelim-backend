<?php

namespace App\Jobs;

use App\Models\Material;
use App\Services\OpenRouterService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Generates one class material in the background. Same lifecycle as exams:
 * created up front in `processing` with credits reserved; this fills the
 * content and marks it `completed`, or marks it `failed` and refunds.
 */
class GenerateMaterialJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 15;

    public int $timeout = 300;

    public function __construct(
        public int $materialId,
        public string $requestedLanguage,
    ) {}

    public function handle(OpenRouterService $ai): void
    {
        $material = Material::with('documents')->find($this->materialId);
        if (! $material || $material->status !== Material::STATUS_PROCESSING) {
            return;
        }

        try {
            $result = $ai->generateMaterial(
                $material->documents,
                $this->requestedLanguage,
                $material->kind,
                $material->instructions,
                $material->title,
            );
        } catch (Throwable $e) {
            $this->failMaterial($material, $e->getMessage());

            return;
        }

        $language = strtolower(trim($this->requestedLanguage)) === 'auto'
            ? ($result['language'] ?: 'English')
            : $this->requestedLanguage;

        $material->update([
            'content' => $result['content'],
            'language' => $language,
            'status' => Material::STATUS_COMPLETED,
            'model_used' => $result['model'],
            'error_message' => null,
        ]);

        WarmMathImages::forMaterial($material);
    }

    public function failed(Throwable $e): void
    {
        $material = Material::find($this->materialId);
        if ($material) {
            $this->failMaterial($material, $e->getMessage());
        }
    }

    private function failMaterial(Material $material, string $message): void
    {
        DB::transaction(function () use ($material, $message) {
            // Refund the reserved credits (only once).
            if ($material->status === Material::STATUS_PROCESSING && $material->credits_spent > 0 && $material->user) {
                $material->user->grantCredits($material->credits_spent, 'Refund – material failed: "'.$material->title.'"');
            }

            $material->update([
                'status' => Material::STATUS_FAILED,
                'error_message' => mb_substr($message, 0, 500),
            ]);
        });
    }
}
