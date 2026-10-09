<?php

namespace App\Support;

use App\Models\Question;
use App\Models\QuestionSet;

/**
 * Where everything on a printed answer sheet is, in millimetres on A4 — the
 * one description both the printed sheet (pdf/answer-sheet) and the phone
 * that reads it back (frontend lib/omr) work from, so print and reading
 * cannot drift apart.
 *
 * A sheet has four solid corner markers (to find and straighten the page in
 * a photo), a QR code (which sheet, which page), a box for the student's
 * name, and an answer block per question, in the test's order:
 *
 *   choice   one row of bubbles, A, B, C… (multiple choice, true/false)
 *   grid     a row of bubbles per item (matching: which letter goes with
 *            item 1, 2…; ordering: which item stands 1st, 2nd…)
 *   digits   columns to write a number in and mark it, digit by digit, with
 *            "−" and "," (DİM-style coded answers, for numeric fill-ins)
 *   write    a framed box for a written answer, graded from its picture
 *
 * Bubble blocks flow down three columns; written boxes follow, full width;
 * what does not fit goes on a second page with its own markers and QR code.
 */
final class SheetLayout
{
    public const VERSION = 1;

    public const PAGE_W = 210.0;

    public const PAGE_H = 297.0;

    /** Corner markers: solid squares, centred this far in from each edge. */
    public const MARK_SIZE = 7.0;

    public const MARK_INSET = 12.0;

    public const QR = ['x' => 166.0, 'y' => 17.0, 'size' => 24.0];

    private const AREA_X = 18.0;

    private const AREA_W = 174.0;

    private const COLUMNS = 3;

    private const TOP_FIRST = 54.0;

    private const TOP_NEXT = 46.0;

    private const BOTTOM = 277.0;

    private const ROW = 7.0;

    private const STEP = 7.0;

    private const R = 2.4;

    private const LABEL = 9.0;

    private const DIGIT_COLUMNS = 5;

    private const DIGIT_ROW = 5.0;

    private const DIGIT_STEP = 6.0;

    private const DIGIT_R = 2.1;

    /** The symbols a digit column offers, top to bottom. */
    public const DIGIT_VALUES = ['-', ',', '0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];

    private const LETTERS = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H'];

    /**
     * The sheet for one variant.
     *
     * @return array<string, mixed>
     */
    public static function layout(QuestionSet $set): array
    {
        // Columns as tall as the page allows — unless shorter, balanced ones
        // leave room for the written boxes on fewer pages.
        $best = self::flow($set, self::BOTTOM);
        for ($limit = self::BOTTOM - 5; $limit > self::TOP_FIRST + 20; $limit -= 5) {
            $try = self::flow($set, $limit);
            if ($try['pages'] < $best['pages']) {
                $best = $try;
            }
        }

        return $best['layout'];
    }

    /**
     * Bubble blocks down the columns no lower than `limit`, written boxes
     * under them.
     *
     * @return array{layout: array<string, mixed>, pages: int}
     */
    private static function flow(QuestionSet $set, float $limit): array
    {
        $colW = self::AREA_W / self::COLUMNS;
        $page = 1;
        $col = 0;
        $y = self::TOP_FIRST;
        $bottoms = [1 => self::TOP_FIRST];
        $blocks = [];
        $written = [];

        foreach ($set->questions->values() as $i => $q) {
            $n = $i + 1;
            $block = self::block($q, $n);
            if ($block === null) {
                continue;
            }
            if ($block['type'] === 'write') {
                $written[] = $block;

                continue;
            }
            // Next column, then next page, when it does not fit.
            if ($y + $block['h'] > ($page === 1 ? $limit : self::BOTTOM)) {
                $col++;
                $y = $page === 1 ? self::TOP_FIRST : self::TOP_NEXT;
                if ($col >= self::COLUMNS) {
                    $col = 0;
                    $page++;
                    $y = self::TOP_NEXT;
                }
            }
            $blocks[] = self::place($block, $page, self::AREA_X + $col * $colW + 2, $y);
            $y += $block['h'] + 2;
            $bottoms[$page] = max($bottoms[$page] ?? 0, $y);
        }

        // Written answers: full width, under the bubbles.
        $y = $bottoms[$page] + 3;
        foreach ($written as $block) {
            if ($y + $block['h'] > self::BOTTOM) {
                $page++;
                $y = self::TOP_NEXT;
            }
            $blocks[] = self::place($block, $page, self::AREA_X, $y);
            $y += $block['h'] + 3;
        }

        $inset = self::MARK_INSET;

        return ['pages' => $page, 'layout' => [
            'version' => self::VERSION,
            'page' => ['w' => self::PAGE_W, 'h' => self::PAGE_H],
            'pages' => $page,
            'markers' => [
                ['x' => $inset, 'y' => $inset],
                ['x' => self::PAGE_W - $inset, 'y' => $inset],
                ['x' => self::PAGE_W - $inset, 'y' => self::PAGE_H - $inset],
                ['x' => $inset, 'y' => self::PAGE_H - $inset],
            ],
            'marker_size' => self::MARK_SIZE,
            'qr' => self::QR,
            'name_box' => ['x' => 18.0, 'y' => 34.0, 'w' => 100.0, 'h' => 12.0],
            'blocks' => $blocks,
        ]];
    }

    /** The value a numeric fill-in has on paper, or null when it is not one a digit grid can hold. */
    public static function numeric(Question $q): ?string
    {
        $a = trim((string) $q->answer);
        if (! preg_match('/^-?\d+([.,]\d+)?$/', $a)) {
            return null;
        }

        return mb_strlen(str_replace('.', ',', $a)) <= self::DIGIT_COLUMNS ? $a : null;
    }

    /** @return array<string, mixed>|null a block, sized, not yet placed */
    private static function block(Question $q, int $n): ?array
    {
        $base = ['qid' => $q->id, 'n' => $n];
        switch ($q->type) {
            case Question::TYPE_MCQ:
            case Question::TYPE_TRUE_FALSE:
                $count = min(count(self::LETTERS), max(2, count($q->options ?? [])));

                return $base + ['type' => 'choice', 'w' => self::LABEL + $count * self::STEP, 'h' => self::ROW, 'options' => $count];

            case Question::TYPE_MATCHING:
            case Question::TYPE_ORDERING:
                $count = min(count(self::LETTERS), count($q->options ?? []));
                if ($count < 2) {
                    return null;
                }

                return $base + ['type' => 'grid', 'w' => self::LABEL + $count * self::STEP, 'h' => self::ROW * ($count + 1) + 2, 'options' => $count, 'rows' => $count];

            case Question::TYPE_FILL_BLANK:
                if (self::numeric($q) !== null) {
                    return $base + ['type' => 'digits', 'w' => self::LABEL + self::DIGIT_COLUMNS * self::DIGIT_STEP, 'h' => 6 + 7 + count(self::DIGIT_VALUES) * self::DIGIT_ROW + 2];
                }

                return $base + ['type' => 'write', 'w' => self::AREA_W, 'h' => 14.0];

            case Question::TYPE_OPEN:
                return $base + ['type' => 'write', 'w' => self::AREA_W, 'h' => 40.0];
        }

        return null;
    }

    /**
     * A block at its place, with its bubbles: each field is one answer to
     * read (a choice, a matching row, a digit column) and lists its bubbles
     * with the value each one means.
     *
     * @param  array<string, mixed>  $b
     * @return array<string, mixed>
     */
    private static function place(array $b, int $page, float $x, float $y): array
    {
        $b['page'] = $page;
        $b['x'] = round($x, 2);
        $b['y'] = round($y, 2);
        $fields = [];
        $cx0 = $x + self::LABEL + self::STEP / 2;

        if ($b['type'] === 'choice') {
            $fields[] = ['key' => 'answer', 'bubbles' => array_map(fn ($i) => [
                'x' => round($cx0 + $i * self::STEP, 2), 'y' => round($y + self::ROW / 2, 2), 'r' => self::R, 'v' => $i, 'label' => self::LETTERS[$i],
            ], range(0, $b['options'] - 1))];
        } elseif ($b['type'] === 'grid') {
            for ($row = 0; $row < $b['rows']; $row++) {
                $cy = $y + self::ROW * ($row + 1) + self::ROW / 2;
                $fields[] = ['key' => (string) $row, 'label' => (string) ($row + 1), 'bubbles' => array_map(fn ($i) => [
                    'x' => round($cx0 + $i * self::STEP, 2), 'y' => round($cy, 2), 'r' => self::R, 'v' => $i, 'label' => self::LETTERS[$i],
                ], range(0, $b['options'] - 1))];
            }
        } elseif ($b['type'] === 'digits') {
            for ($c = 0; $c < self::DIGIT_COLUMNS; $c++) {
                $cx = $x + self::LABEL + self::DIGIT_STEP * $c + self::DIGIT_STEP / 2;
                $fields[] = ['key' => (string) $c, 'bubbles' => array_map(fn ($i) => [
                    'x' => round($cx, 2), 'y' => round($y + 6 + 7 + self::DIGIT_ROW * $i + self::DIGIT_ROW / 2, 2), 'r' => self::DIGIT_R, 'v' => self::DIGIT_VALUES[$i], 'label' => self::DIGIT_VALUES[$i] === '-' ? '−' : self::DIGIT_VALUES[$i],
                ], array_keys(self::DIGIT_VALUES))];
            }
        }
        $b['fields'] = $fields;

        return $b;
    }

    /**
     * What a read sheet means for one question, in the answer format the
     * grader takes (App\Support\QuestionGrading), from the value read in each
     * field (null = nothing marked).
     *
     * @param  array<string, mixed>  $block
     * @param  array<string, int|string|null>  $read
     */
    public static function answerFor(Question $q, array $block, array $read): mixed
    {
        return match ($block['type']) {
            'choice' => is_numeric($read['answer'] ?? null) ? (int) $read['answer'] : null,
            'grid' => array_map(fn ($row) => is_numeric($read[(string) $row] ?? null) ? (int) $read[(string) $row] : -1, range(0, $block['rows'] - 1)),
            'digits' => self::number($q, $read),
            default => null,
        };
    }

    /** The number marked in digit columns, written with the decimal sign the answer key uses. */
    private static function number(Question $q, array $read): ?string
    {
        $s = '';
        for ($c = 0; $c < self::DIGIT_COLUMNS; $c++) {
            $s .= (string) ($read[(string) $c] ?? '');
        }
        if ($s === '') {
            return null;
        }

        return str_contains((string) $q->answer, '.') ? str_replace(',', '.', $s) : $s;
    }
}
