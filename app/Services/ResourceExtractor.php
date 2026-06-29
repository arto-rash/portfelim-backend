<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;
use ZipArchive;

/**
 * Extracts plain text from resource types the AI model can't read directly
 * (DOCX, PPTX, web pages). Images and PDFs are sent to the model as-is, so they
 * are NOT handled here. Output is capped so a huge document can't blow the prompt.
 */
class ResourceExtractor
{
    private const MAX_CHARS = 20000;

    /** Returns extracted text for docx/pptx, or null for types the model reads natively. */
    public function fromFile(string $absolutePath, string $originalName): ?string
    {
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        return match ($ext) {
            'docx' => $this->fromOfficeXml($absolutePath, ['word/document.xml'], 'w:t', '</w:p>'),
            'pptx' => $this->fromPptx($absolutePath),
            default => null,
        };
    }

    public function fromUrl(string $url): string
    {
        $response = Http::timeout(20)
            ->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; Portfelim/1.0)'])
            ->get($url);

        if ($response->failed()) {
            throw new RuntimeException('Could not fetch that URL (HTTP '.$response->status().').');
        }

        $html = $response->body();
        $html = preg_replace('#<script\b[^>]*>.*?</script>#is', ' ', $html) ?? $html;
        $html = preg_replace('#<style\b[^>]*>.*?</style>#is', ' ', $html) ?? $html;

        $text = trim((string) html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $text = (string) preg_replace('/\s+/u', ' ', $text);

        if ($text === '') {
            throw new RuntimeException('That URL returned no readable text.');
        }

        return $this->cap($text);
    }

    private function fromPptx(string $path): ?string
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            return null;
        }

        $slides = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if ($name !== false && preg_match('#^ppt/slides/slide\d+\.xml$#', $name)) {
                $slides[$name] = $zip->getFromName($name) ?: '';
            }
        }
        $zip->close();

        ksort($slides, SORT_NATURAL);
        $text = '';
        foreach ($slides as $xml) {
            $text .= $this->xmlText($xml, 'a:t')."\n";
        }

        $text = trim($text);

        return $text === '' ? null : $this->cap($text);
    }

    /**
     * @param  array<int, string>  $entries
     */
    private function fromOfficeXml(string $path, array $entries, string $tag, ?string $paragraphTag): ?string
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            return null;
        }

        $text = '';
        foreach ($entries as $entry) {
            $xml = $zip->getFromName($entry);
            if ($xml !== false) {
                if ($paragraphTag !== null) {
                    $xml = str_replace($paragraphTag, "\n", $xml);
                }
                $text .= $this->xmlText($xml, $tag)."\n";
            }
        }
        $zip->close();

        $text = trim($text);

        return $text === '' ? null : $this->cap($text);
    }

    private function xmlText(string $xml, string $tag): string
    {
        $pattern = '#<'.preg_quote($tag, '#').'[^>]*>(.*?)</'.preg_quote($tag, '#').'>#s';
        preg_match_all($pattern, $xml, $matches);

        $parts = array_map(
            fn (string $t): string => html_entity_decode($t, ENT_QUOTES | ENT_XML1, 'UTF-8'),
            $matches[1] ?? [],
        );

        return trim(implode(' ', $parts));
    }

    private function cap(string $text): string
    {
        return mb_substr($text, 0, self::MAX_CHARS);
    }
}
