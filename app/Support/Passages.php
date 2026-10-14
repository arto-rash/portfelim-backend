<?php

namespace App\Support;

/**
 * Reading passages: a run of consecutive questions carrying the same text
 * (spaces around it aside, as the quiz shuffle groups them) shares one
 * passage, printed once above the run.
 */
class Passages
{
    /**
     * Where each run starts, mapped to the index of its last question:
     * [0 => 3] means questions 1–4 share the passage printed above question 1.
     *
     * @param  iterable<int, mixed>  $questions  question models or arrays, in print order
     * @return array<int, int>
     */
    public static function runs(iterable $questions): array
    {
        $runs = [];
        $start = null;
        $prev = '';
        $i = -1;
        foreach ($questions as $q) {
            $i++;
            $text = trim((string) (is_array($q) ? ($q['passage'] ?? '') : ($q->passage ?? '')));
            if ($text !== $prev || $text === '') {
                $start = $text === '' ? null : $i;
            }
            if ($start !== null) {
                $runs[$start] = $i;
            }
            $prev = $text;
        }

        return $runs;
    }
}
