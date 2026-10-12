<?php

namespace App\Services\Textbooks;

use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Free local OCR with the `tesseract` CLI (config curriculum.ocr_tools.tesseract).
 * One TSV run gives both the text and each word's confidence.
 *
 *   Mac:    brew install tesseract tesseract-lang
 *   Ubuntu: apt install tesseract-ocr tesseract-ocr-aze tesseract-ocr-rus
 */
class TesseractOcr
{
    private ?array $langs = null;

    public function binary(): string
    {
        return (string) config('curriculum.ocr_tools.tesseract', 'tesseract');
    }

    /** Installed language packs ([] when tesseract is missing). @return array<int, string> */
    public function languages(): array
    {
        if ($this->langs !== null) {
            return $this->langs;
        }
        try {
            $r = Process::timeout(30)->run([$this->binary(), '--list-langs']);
        } catch (\Throwable) {
            return $this->langs = [];
        }
        if (! $r->successful()) {
            return $this->langs = [];
        }
        $lines = preg_split('/\R/u', mb_scrub(trim($r->output().$r->errorOutput()), 'UTF-8')) ?: [];

        return $this->langs = array_values(array_filter(array_map('trim', $lines), fn ($l) => $l !== '' && ! str_contains($l, ' ')));
    }

    /** Whether every pack in "aze+eng" is installed. */
    public function supports(string $langs): bool
    {
        $have = $this->languages();

        return $have !== [] && array_diff(explode('+', $langs), $have) === [];
    }

    /**
     * @return array{text: string, conf: float, words: int}
     */
    public function recognize(string $image, string $langs): array
    {
        $ext = str_starts_with($image, "\x89PNG") ? 'png' : 'jpg';
        $stem = (string) tempnam(sys_get_temp_dir(), 'ocr');
        @unlink($stem);
        $path = $stem.'.'.$ext;
        file_put_contents($path, $image);
        try {
            $r = Process::timeout(180)->run([$this->binary(), $path, 'stdout', '-l', $langs, '--psm', '3', 'tsv']);
            if (! $r->successful()) {
                throw new RuntimeException('tesseract failed: '.trim($r->errorOutput()));
            }

            return self::parseTsv($r->output());
        } finally {
            @unlink($path);
        }
    }

    /**
     * Tesseract TSV → text (lines in reading order) + mean word confidence.
     *
     * @return array{text: string, conf: float, words: int}
     */
    public static function parseTsv(string $tsv): array
    {
        $lines = [];
        $confs = [];
        $prevPar = null;
        // /u matters: without it \R also matches the byte 0x85, which is half
        // of the Cyrillic "х" (D1 85) – every Russian page broke apart there.
        foreach (preg_split('/\R/u', mb_scrub($tsv, 'UTF-8')) ?: [] as $i => $row) {
            $c = explode("\t", $row);
            if ($i === 0 || count($c) < 12 || $c[0] !== '5') {
                continue; // header, or not a word row
            }
            $word = trim($c[11]);
            if ($word === '' || (float) $c[10] < 0) {
                continue;
            }
            $par = $c[2].'.'.$c[3];
            $key = $par.'.'.$c[4];
            if (! isset($lines[$key]) && $prevPar !== null && $prevPar !== $par) {
                $lines[$key.'#gap'] = ''; // blank line between paragraphs
            }
            $lines[$key] = isset($lines[$key]) ? $lines[$key].' '.$word : $word;
            $prevPar = $par;
            $confs[] = (float) $c[10];
        }

        return [
            'text' => trim(implode("\n", $lines)),
            'conf' => $confs === [] ? 0.0 : round(array_sum($confs) / count($confs), 1),
            'words' => count($confs),
        ];
    }
}
