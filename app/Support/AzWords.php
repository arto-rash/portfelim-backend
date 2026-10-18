<?php

namespace App\Support;

/**
 * Turkish words the model slips into Azerbaijani text. "hücrə" (Turkish
 * "hücre") is a spreadsheet cell: in Azerbaijani it is "xana". The word
 * keeps its endings, turned to back vowels: hücrəsində → xanasında.
 */
class AzWords
{
    public static function fix(string $text): string
    {
        if ($text === '' || ! preg_match('/hücrə/iu', $text)) {
            return $text;
        }

        return (string) preg_replace_callback('/\b(H|h)ücrə(\p{Ll}*)/u', function (array $m) {
            $ending = strtr($m[2], ['ə' => 'a', 'i' => 'ı', 'ü' => 'u', 'ö' => 'o', 'e' => 'a']);

            // A vowel ending stuck to the word (hücrəyə) keeps its buffer consonant: xanaya.
            return ($m[1] === 'H' ? 'X' : 'x').'ana'.$ending;
        }, $text);
    }
}
