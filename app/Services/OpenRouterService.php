<?php

namespace App\Services;

use App\Models\Document;
use App\Support\ExamMarkup;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class OpenRouterService
{
    /**
     * Generate exam questions from uploaded documents + instructions.
     *
     * @param  Collection<int, Document>  $documents
     * @return array{model: string, questions: array<int, array<string, mixed>>}
     */
    public function generateQuestions(
        Collection $documents,
        string $language,
        int $numMcq,
        int $numOpen,
        ?string $instructions = null,
    ): array {
        $apiKey = config('services.openrouter.key');

        if (empty($apiKey)) {
            throw new RuntimeException('OPENROUTER_API_KEY is not set. Add it to your .env file.');
        }

        $model = config('services.openrouter.model');

        $payload = [
            'model' => $model,
            'messages' => [
                ['role' => 'system', 'content' => $this->systemPrompt($language, $numMcq, $numOpen)],
                ['role' => 'user', 'content' => $this->buildUserContent($documents, $language, $numMcq, $numOpen, $instructions)],
            ],
            'response_format' => $this->responseFormat(),
            // Cap output size: an exam never needs the model's 64k default, and an
            // uncapped request makes OpenRouter reserve credit for the full max.
            'max_tokens' => $this->maxTokens($numMcq + $numOpen),
        ];

        // Only attach the PDF parser plugin if a PDF was uploaded.
        if ($documents->contains(fn (Document $d) => $d->isPdf())) {
            $payload['plugins'] = [[
                'id' => 'file-parser',
                'pdf' => ['engine' => config('services.openrouter.pdf_engine', 'native')],
            ]];
        }

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer '.$apiKey,
                'HTTP-Referer' => (string) config('services.openrouter.site_url'),
                'X-Title' => (string) config('services.openrouter.app_name'),
            ])
                ->connectTimeout(15) // fail fast on DNS/connection problems
                ->timeout((int) config('services.openrouter.timeout', 240))
                ->acceptJson()
                ->post(rtrim((string) config('services.openrouter.base_url'), '/').'/chat/completions', $payload);
        } catch (ConnectionException $e) {
            throw new RuntimeException(
                'The AI service took too long to respond. Large PDFs are slow to read — try a smaller or '
                .'lower-resolution file, fewer questions, or fewer variants.',
            );
        }

        if ($response->failed()) {
            $message = $response->json('error.message') ?? $response->body();
            throw new RuntimeException('OpenRouter request failed: '.$message);
        }

        $content = $response->json('choices.0.message.content');

        if (! is_string($content) || $content === '') {
            throw new RuntimeException('OpenRouter returned an empty response.');
        }

        $parsed = $this->decodeJson($content);
        $questions = $parsed['questions'] ?? null;

        if (! is_array($questions) || $questions === []) {
            throw new RuntimeException('The AI did not return any questions. Try again or adjust your inputs.');
        }

        return [
            'model' => $response->json('model') ?? $model,
            'language' => is_string($parsed['language'] ?? null) ? trim($parsed['language']) : '',
            'questions' => $this->normalizeQuestions($questions),
        ];
    }

    /**
     * Roughly size the output budget to the number of questions requested.
     * ~500 tokens/question is generous; capped so a huge request stays bounded.
     */
    private function maxTokens(int $totalQuestions): int
    {
        $override = (int) config('services.openrouter.max_tokens', 0);
        if ($override > 0) {
            return $override;
        }

        return min(32000, 1500 + ($totalQuestions * 500));
    }

    private function isAuto(string $language): bool
    {
        return strtolower(trim($language)) === 'auto';
    }

    private function systemPrompt(string $language, int $numMcq, int $numOpen): string
    {
        $langRule = $this->isAuto($language)
            ? '- Detect the primary language of the teaching materials and write EVERYTHING (questions, options, '
                ."answers, explanations) in that SAME language. With no materials, use the language of the teacher's "
                .'instructions, otherwise English.'
            : "- Write EVERYTHING (questions, options, answers, explanations) in {$language}.";

        // Single-quoted so the $ and \ in the LaTeX examples stay literal — a
        // heredoc would interpolate "$z" as a PHP variable and break generation.
        $mathRule = 'Whenever a question, option or answer contains a mathematical FORMULA — anything with a '
            .'fraction, root, summation, integral, a Greek letter, a bar/hat over a symbol, or a variable that '
            .'carries a subscript/superscript — write that ENTIRE formula as ONE LaTeX expression inside single '
            .'dollar signs $...$. Subscripts use _ and superscripts use ^. Examples (note y_i, not "yi"): '
            .'$\bar{y} = \frac{1}{n}\sum_{i=1}^{n} y_i$, $s = \sqrt{\frac{\sum_{i=1}^{n}(y_i - \bar{y})^2}{n-1}}$, '
            .'$z = \frac{y - \mu}{\sigma}$. Never write an index or power as plain text (write $y_i$ not '
            .'"yi", $x^2$ not "x2"). Keep each formula fully inside one $...$ — do NOT mix plain text with LaTeX '
            .'inside it, and never use \[ \], \( \), $$ $$, backticks, HTML or markdown.';

        return <<<PROMPT
        You are an expert exam author. You create high-quality assessment questions strictly from the
        teaching materials a teacher provides (images of pages, a syllabus, or a PDF) together with their
        instructions.

        Rules:
        {$langRule}
        - Produce EXACTLY {$numMcq} multiple-choice question(s) (type "mcq") and EXACTLY {$numOpen} open-ended
          question(s) (type "open").
        - For each "mcq": provide exactly 4 plausible options, with EXACTLY ONE correct. The "answer" field
          MUST be the full text of the correct option, copied verbatim from "options".
        - For each "open": leave "options" as an empty array. The "answer" field is a concise model answer /
          marking guidance the teacher can edit.
        - Ground questions in the supplied materials. Only if the materials are insufficient, fall back to the
          teacher's topic/instructions.
        - Keep each "explanation" short (one or two sentences). Set "points" to a sensible positive integer
          (default 1).
        - For a SINGLE standalone superscript/subscript in ordinary prose, use this lightweight markup:
          ^{...} superscript and _{...} subscript — e.g. x^{2}, H_{2}O, Fe^{3+}, 10^{-9}, CO_{2}. Always mark
          it — never leave an index/power as plain text.
        - {$mathRule}
        - Set "language" to the English name of the language you wrote in (e.g. "Azerbaijani", "Russian", "English").
        - Return ONLY the JSON object described by the schema. No prose, no markdown fences.
        PROMPT;
    }

    /**
     * @param  Collection<int, Document>  $documents
     * @return array<int, array<string, mixed>>
     */
    private function buildUserContent(
        Collection $documents,
        string $language,
        int $numMcq,
        int $numOpen,
        ?string $instructions,
    ): array {
        $intro = $this->isAuto($language)
            ? "Generate {$numMcq} multiple-choice and {$numOpen} open-ended questions based on the attached "
                .'teaching material, written in the same language as that material.'
            : "Generate {$numMcq} multiple-choice and {$numOpen} open-ended questions in {$language} "
                .'based on the attached teaching material.';

        if (! empty($instructions)) {
            $intro .= "\n\nTeacher's additional instructions:\n".$instructions;
        }

        if ($documents->isEmpty()) {
            $intro .= "\n\n(No files were attached — base the questions on the instructions above.)";
        }

        $content = [['type' => 'text', 'text' => $intro]];
        $attached = 0; // how many documents actually contributed content

        foreach ($documents as $document) {
            // DOCX/PPTX/URL resources contribute pre-extracted text (the model can't
            // read those formats), while images and PDFs are sent as binaries.
            if ($document->isTextResource()) {
                $label = $document->title ?: $document->original_name;
                $content[] = [
                    'type' => 'text',
                    'text' => "Material from \"{$label}\":\n".$document->extracted_text,
                ];
                $attached++;

                continue;
            }

            $absolutePath = Storage::disk('local')->path($document->path);

            if (! is_file($absolutePath)) {
                continue; // file gone (e.g. ephemeral disk wiped on restart) — handled below
            }

            $base64 = base64_encode((string) file_get_contents($absolutePath));
            $mime = $document->isPdf() ? 'application/pdf' : ($document->mime_type ?: 'application/octet-stream');
            $dataUrl = 'data:'.$mime.';base64,'.$base64;

            if ($document->isImage()) {
                $content[] = ['type' => 'image_url', 'image_url' => ['url' => $dataUrl]];
                $attached++;
            } elseif ($document->isPdf()) {
                $content[] = [
                    'type' => 'file',
                    'file' => ['filename' => $document->original_name, 'file_data' => $dataUrl],
                ];
                $attached++;
            }
        }

        // The teacher attached material but we couldn't include ANY of it — fail
        // loudly instead of letting the model invent an unrelated topic.
        if ($documents->isNotEmpty() && $attached === 0) {
            throw new RuntimeException(
                "We couldn't read any of your uploaded material — the file may not have been saved or its "
                .'format is unsupported. Please re-upload the file and try again.',
            );
        }

        return $content;
    }

    private function responseFormat(): array
    {
        return [
            'type' => 'json_schema',
            'json_schema' => [
                'name' => 'exam',
                'strict' => true,
                'schema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => [
                        'language' => ['type' => 'string'],
                        'questions' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'additionalProperties' => false,
                                'properties' => [
                                    'type' => ['type' => 'string', 'enum' => ['mcq', 'open']],
                                    'prompt' => ['type' => 'string'],
                                    'options' => ['type' => 'array', 'items' => ['type' => 'string']],
                                    'answer' => ['type' => 'string'],
                                    'explanation' => ['type' => 'string'],
                                    'points' => ['type' => 'integer'],
                                ],
                                'required' => ['type', 'prompt', 'options', 'answer', 'explanation', 'points'],
                            ],
                        ],
                    ],
                    'required' => ['language', 'questions'],
                ],
            ],
        ];
    }

    private function decodeJson(string $content): array
    {
        // Strip ```json fences if a model added them despite instructions.
        $clean = trim($content);
        $clean = preg_replace('/^```(?:json)?/i', '', $clean);
        $clean = preg_replace('/```$/', '', (string) $clean);
        $clean = trim((string) $clean);

        $data = json_decode($clean, true);

        if (! is_array($data)) {
            throw new RuntimeException('Could not parse the AI response as JSON.');
        }

        return $data;
    }

    /**
     * @param  array<int, mixed>  $questions
     * @return array<int, array<string, mixed>>
     */
    private function normalizeQuestions(array $questions): array
    {
        $normalized = [];

        foreach ($questions as $q) {
            if (! is_array($q) || empty($q['prompt'])) {
                continue;
            }

            $type = ($q['type'] ?? 'open') === 'mcq' ? 'mcq' : 'open';
            $options = $type === 'mcq' && is_array($q['options'] ?? null)
                ? array_values(array_filter(
                    array_map(fn ($o) => ExamMarkup::stripCodeFences((string) $o), $q['options']),
                    fn ($o) => $o !== '',
                ))
                : [];

            $explanation = isset($q['explanation']) ? ExamMarkup::stripCodeFences((string) $q['explanation']) : '';

            $normalized[] = [
                'type' => $type,
                'prompt' => ExamMarkup::stripCodeFences((string) $q['prompt']),
                'options' => $options,
                'answer' => isset($q['answer']) ? ExamMarkup::stripCodeFences((string) $q['answer']) : '',
                'explanation' => $explanation !== '' ? $explanation : null,
                'points' => max(1, (int) ($q['points'] ?? 1)),
            ];
        }

        return $normalized;
    }
}
