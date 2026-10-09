<?php

namespace App\Support;

/**
 * Pictures inside question text, in the two forms text is stored in:
 * editor HTML holds <img data-picture="{sha1}.jpg" width="280">, plain
 * markup (what the AI writes) holds [[pic:{sha1}.jpg|280]]. Either names
 * one of our stored pictures (FigurePictures) by its hash; renderers
 * rebuild the picture from that name alone.
 *
 * The AI never sees either form. A refine shows it [[picture 1]] and puts
 * the picture back where the marker comes back — and at the end if the
 * marker does not, so a rewrite never loses a teacher's picture. Readers
 * that only read text (grading, examples) see "[picture]".
 */
final class InlinePictures
{
    public const NAME = '[a-f0-9]{40}\.(?:jpg|png)';

    private const TAG = '/<img\b[^>]*\bdata-picture="('.self::NAME.')"[^>]*>/i';

    private const TOKEN = '/\[\[pic:('.self::NAME.')(?:\|(\d+))?\]\]/';

    private const MARKER = '/\[\[\s*picture\s+(\d+)\s*\]\]/i';

    /**
     * The text for the model, each picture a numbered marker; $pictures gets
     * them by number.
     *
     * @param  array<int, array{file: string, width: int}>  $pictures
     */
    public static function aside(string $text, ?array &$pictures): string
    {
        $pictures = [];
        $take = function (string $file, int $width) use (&$pictures): string {
            $pictures[count($pictures) + 1] = ['file' => $file, 'width' => $width];

            return '[[picture '.count($pictures).']]';
        };
        $text = preg_replace_callback(self::TAG, fn (array $m): string => $take($m[1], preg_match('/\bwidth="(\d+)"/', $m[0], $w) ? (int) $w[1] : 0), $text) ?? $text;

        return preg_replace_callback(self::TOKEN, fn (array $m): string => $take($m[1], (int) ($m[2] ?? 0)), $text) ?? $text;
    }

    /**
     * The model's text with its markers turned back into pictures: a tag in
     * HTML, a token in markup. A marker repeated is kept once; one it
     * invented is dropped; a picture it left out comes back at the end.
     *
     * @param  array<int, array{file: string, width: int}>  $pictures
     */
    public static function back(string $text, array $pictures): string
    {
        if ($pictures === []) {
            return preg_replace(self::MARKER, '', $text) ?? $text;
        }
        $html = (bool) preg_match('/<(p|br|strong|em|span|ul|ol|table)\b/i', $text);
        $placed = [];
        $text = preg_replace_callback(self::MARKER, function (array $m) use ($pictures, $html, &$placed): string {
            $n = (int) $m[1];
            if (! isset($pictures[$n]) || isset($placed[$n])) {
                return '';
            }
            $placed[$n] = true;

            return self::render($pictures[$n], $html);
        }, $text) ?? $text;

        foreach ($pictures as $n => $picture) {
            if (! isset($placed[$n])) {
                $text .= $html ? '<p>'.self::render($picture, true).'</p>' : "\n".self::render($picture, false);
            }
        }

        return $text;
    }

    /** For a reader of plain text — the grader, examples for the model: where a picture was. */
    public static function describe(string $text): string
    {
        return preg_replace([self::TAG, self::TOKEN], '[picture]', $text) ?? $text;
    }

    /** @param  array{file: string, width: int}  $picture */
    private static function render(array $picture, bool $html): string
    {
        $width = $picture['width'] > 0 ? $picture['width'] : 280;

        return $html
            ? '<img data-picture="'.$picture['file'].'" width="'.$width.'">'
            : '[[pic:'.$picture['file'].'|'.$width.']]';
    }
}
