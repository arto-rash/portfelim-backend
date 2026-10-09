<?php

namespace App\Support;

use App\Models\Quiz;
use App\Models\QuizSubmission;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

/**
 * A quiz's results as an Excel file: a row per student with a column per
 * question (their points), and a sheet with each question's numbers from
 * QuizAnalysis. Headings in the teacher's language.
 */
final class QuizExport
{
    public static function xlsx(Quiz $quiz, string $path): void
    {
        $analysis = QuizAnalysis::of($quiz);
        $subs = $quiz->submissions()->whereNotNull('submitted_at')->with('questionSet.questions')->orderBy('student_name')->get();
        $h = fn (string $key) => trans("quiz.export.$key");
        $bold = (new Style)->setFontBold();

        $writer = new Writer;
        $writer->openToFile($path);
        $writer->getCurrentSheet()->setName(mb_substr($h('students'), 0, 31));

        $columns = $subs->max(fn (QuizSubmission $s) => $s->questionSet->questions->count()) ?? 0;
        $writer->addRow(Row::fromValues([
            $h('student'), $h('variant'), $h('submitted_at'), $h('minutes'),
            ...array_map(fn ($i) => $h('q').($i + 1), range(0, max(0, $columns - 1))),
            $h('total'), $h('max'), '%', $h('left_page'), $h('pasted'),
        ], $bold));

        foreach ($subs as $sub) {
            $t = $sub->totals();
            $grades = $sub->effectiveGrades();
            $points = $sub->questionSet->questions->map(function ($q) use ($sub, $grades) {
                if (QuestionGrading::isAutoGraded($q)) {
                    return round(QuestionGrading::score($q, ($sub->answers ?? [])[$q->id] ?? null), 2);
                }

                return array_key_exists($q->id, $grades) ? $grades[$q->id] : '';
            })->pad($columns, '')->all();
            $writer->addRow(Row::fromValues([
                $sub->student_name,
                $sub->questionSet->variant_number,
                $sub->submitted_at->copy()->setTimezone('Asia/Baku')->format('d.m.Y H:i'),
                round($sub->submitted_at->diffInSeconds($sub->created_at, true) / 60, 1),
                ...$points,
                $t['total'], $t['total_max'],
                $t['total_max'] > 0 ? round($t['total'] / $t['total_max'] * 100, 1) : 0,
                $sub->integrity['leaves'] ?? '',
                $sub->integrity['pastes'] ?? '',
            ]));
        }

        $writer->addNewSheetAndMakeItCurrent()->setName(mb_substr($h('questions'), 0, 31));
        $writer->addRow(Row::fromValues([$h('variant'), '№', $h('question'), $h('points'), $h('correct'), $h('blank'), $h('trap'), $h('discrimination'), $h('note')], $bold));
        foreach ($analysis['variants'] as $v) {
            foreach ($v['questions'] as $i => $q) {
                $trap = $q['trap'] !== null ? chr(65 + $q['trap']).') '.self::plain((string) ($q['options'][$q['trap']] ?? '')) : '';
                $writer->addRow(Row::fromValues([
                    $v['variant_number'], $i + 1, self::plain($q['prompt']), $q['points'],
                    $q['correct'] ?? '', $q['blank'], $trap, $q['discrimination'] ?? '',
                    implode(', ', array_map(fn ($f) => $h("flag_$f"), $q['flags'])),
                ]));
            }
        }

        $writer->close();
    }

    /** Question text without its markup: formulas' dollar signs, bold marks, tags. */
    private static function plain(string $s): string
    {
        $s = strip_tags(str_replace(['$$', '$', '**', '`'], '', $s));

        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $s)), 0, 300);
    }
}
