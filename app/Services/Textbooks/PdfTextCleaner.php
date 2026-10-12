<?php

namespace App\Services\Textbooks;

/**
 * Repairs the text layer of the trims.edu.az PDFs (QuarkXPress → Distiller):
 *  - Cyrillic schwa "ә" used for the Latin "ə", typographic ligatures (ﬁ, ﬂ);
 *  - Symbol-font glyphs in the private-use area (U+F061 → α, U+F0B0 → °…);
 *  - Calibri "ti"/"tt"/"ft" ligatures that come out as control characters
 *    (Crea\x03ve, is\x04fadə). Their meaning differs per embedded font subset,
 *    so each damaged word is repaired with whichever expansion gives a word
 *    the rest of the book uses most.
 */
class PdfTextCleaner
{
    private const LIGATURES = ['ti', 'tı', 'tt', 'ft', 'fi', 'fı', 'ff', 'fl', 'tf', 'ffi', 'tti'];

    /** Adobe Symbol encoding for the letters/symbols textbooks use (byte → char). */
    private const SYMBOL = [
        'a' => 'α', 'b' => 'β', 'c' => 'χ', 'd' => 'δ', 'e' => 'ε', 'f' => 'φ', 'g' => 'γ', 'h' => 'η',
        'i' => 'ι', 'j' => 'ϕ', 'k' => 'κ', 'l' => 'λ', 'm' => 'μ', 'n' => 'ν', 'o' => 'ο', 'p' => 'π',
        'q' => 'θ', 'r' => 'ρ', 's' => 'σ', 't' => 'τ', 'u' => 'υ', 'w' => 'ω', 'x' => 'ξ', 'y' => 'ψ', 'z' => 'ζ',
        'D' => 'Δ', 'F' => 'Φ', 'G' => 'Γ', 'L' => 'Λ', 'P' => 'Π', 'Q' => 'Θ', 'S' => 'Σ', 'W' => 'Ω',
        'X' => 'Ξ', 'Y' => 'Ψ', 'A' => 'Α', 'B' => 'Β', 'M' => 'Μ', 'N' => 'Ν', 'R' => 'Ρ',
        "\x2D" => '−', "\x5E" => '⊥', "\x7C" => '|', "\xA2" => '′', "\xA3" => '≤', "\xA5" => '∞',
        "\xAE" => '→', "\xB0" => '°', "\xB1" => '±', "\xB2" => '″', "\xB3" => '≥', "\xB4" => '×',
        "\xB7" => '•', "\xB8" => '÷', "\xB9" => '≠', "\xBA" => '≡', "\xBB" => '≈', "\xC6" => '∅',
        "\xC7" => '∩', "\xC8" => '∪', "\xCC" => '⊂', "\xCD" => '⊆', "\xCE" => '∈', "\xCF" => '∉',
        "\xD0" => '∠', "\xD6" => '√', "\xD7" => '·', "\xD9" => '∧', "\xDA" => '∨', "\xDB" => '⇔',
        "\xDE" => '⇒', "\xE1" => '⟨', "\xF1" => '⟩', "\xE5" => '∑', "\xF2" => '∫',
    ];

    /**
     * Clean every page of one book (the whole book is the vocabulary that
     * resolves the damaged ligatures).
     *
     * @param  array<int, string>  $pages
     * @return array<int, string>
     */
    public static function cleanBook(array $pages): array
    {
        $pages = array_map([self::class, 'basic'], $pages);

        $vocab = [];
        foreach ($pages as $text) {
            preg_match_all('/\p{L}{2,}/u', $text, $m);
            foreach ($m[0] as $w) {
                $w = mb_strtolower($w, 'UTF-8');
                $vocab[$w] = ($vocab[$w] ?? 0) + 1;
            }
        }

        // Each control char stands for one ligature within a font subset, and
        // one subset usually sets most of the body text: learn the char's
        // usual expansion from words the book also prints undamaged, then use
        // it for the (agglutinated) forms that appear only damaged.
        $votes = [];
        $exact = function (string $word, string $c) use ($vocab): ?string {
            $best = null;
            $bestN = 0;
            foreach (self::LIGATURES as $lig) {
                $cand = mb_strtolower((string) preg_replace('/[\x01-\x08\x0E-\x1F]/', '', str_replace($c, $lig, $word)), 'UTF-8');
                if (($vocab[$cand] ?? 0) > $bestN) {
                    [$best, $bestN] = [$lig, $vocab[$cand]];
                }
            }

            return $best;
        };

        $pattern = '/[\p{L}\x01-\x08\x0E-\x1F]*[\x01-\x08\x0E-\x1F][\p{L}\x01-\x08\x0E-\x1F]*/u';
        foreach ($pages as $text) {
            preg_match_all($pattern, $text, $m);
            foreach ($m[0] as $word) {
                preg_match_all('/[\x01-\x08\x0E-\x1F]/', $word, $cc);
                foreach (array_unique($cc[0]) as $c) {
                    if (($lig = $exact($word, $c)) !== null) {
                        $votes[$c][$lig] = ($votes[$c][$lig] ?? 0) + 1;
                    }
                }
            }
        }
        $usual = [];
        foreach ($votes as $c => $v) {
            arsort($v);
            $usual[$c] = (string) array_key_first($v);
        }

        $fix = function (array $m) use ($exact, $usual): string {
            $out = $m[0];
            preg_match_all('/[\x01-\x08\x0E-\x1F]/', $out, $cc);
            foreach (array_unique($cc[0]) as $c) {
                $out = str_replace($c, $exact($out, $c) ?? $usual[$c] ?? 'ti', $out);
            }

            return $out;
        };

        return array_map(function (string $text) use ($pattern, $fix) {
            // A control char right after a digit is a degree sign (60\x1e).
            $text = (string) preg_replace('/(?<=\d)[\x01-\x08\x0E-\x1F](?!\p{L})/u', '°', $text);
            $text = (string) preg_replace_callback($pattern, $fix, $text);

            return (string) preg_replace('/[\x01-\x08\x0B\x0E-\x1F]/', '', $text);
        }, $pages);
    }

    /** Character-level fixes that need no context. */
    public static function basic(string $text): string
    {
        $text = strtr($text, [
            'ә' => 'ə', 'Ә' => 'Ə', 'ﬁ' => 'fi', 'ﬂ' => 'fl', 'ﬀ' => 'ff', 'ﬃ' => 'ffi', 'ﬄ' => 'ffl',
            "\u{00AD}" => '-', "\r" => '',
        ]);

        // Symbol-font private-use glyphs U+F020..U+F0FF.
        return (string) preg_replace_callback('/[\x{F020}-\x{F0FF}]/u', function ($m) {
            $byte = chr(mb_ord($m[0], 'UTF-8') - 0xF000);
            if (isset(self::SYMBOL[$byte])) {
                return self::SYMBOL[$byte];
            }

            return ($byte >= ' ' && $byte <= '~') ? $byte : '';
        }, $text);
    }
}
