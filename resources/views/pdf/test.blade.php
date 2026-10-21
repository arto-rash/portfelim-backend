<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        * { font-family: DejaVu Sans, sans-serif; }
        body { font-size: 13.5px; color: #111; line-height: 1.8; }
        /* Formulas size and align themselves (MathImages::tag). */
        sup, sub { font-size: 0.75em; }
        ul { list-style: disc; padding-left: 18px; margin: 3px 0; }
        ol { list-style: decimal; padding-left: 18px; margin: 3px 0; }
        blockquote { border-left: 3px solid #999; padding-left: 8px; color: #555; margin: 4px 0; }
        .figure { margin: 6px 0 6px 18px; }
        .keep { page-break-inside: avoid; }
        .option-figures { margin: 6px 0 4px 18px; } /* kept with its question by .keep */
        /* No grid: the page's td rule drew one, the letters touching its lines. */
        .option-figures td { vertical-align: top; padding: 0 18px 10px 0; border: none; }
        code { background: #f1f1f1; padding: 0 2px; font-family: 'DejaVu Sans Mono', monospace; }
        /* The rule on * would give code's colour spans the page's font. */
        code span, pre span { font-family: 'DejaVu Sans Mono', monospace; }
        pre { background: #f1f1f1; padding: 6px; }
        table { border-collapse: collapse; margin: 4px 0; }
        td, th { border: 1px solid #888; padding: 2px 6px; }
        th { background: #f1f1f1; }
        a { color: #3730a3; }
        hr { border: none; border-top: 1px solid #999; }
        .header { border-bottom: 2px solid #222; padding-bottom: 10px; margin-bottom: 18px; }
        /* dompdf has no flexbox; a float plus an explicit clear is the layout
           that actually survives it. Height only, so the mark never stretches. */
        .brand { float: right; height: 30px; margin-left: 12px; }
        .clear { clear: both; }
        .title { font-size: 20px; font-weight: bold; }
        /* Told apart on paper at a glance: the variant boxed, top right. */
        .variant { float: right; border: 2px solid #222; border-radius: 6px; padding: 3px 10px; margin-left: 12px; font-size: 16px; font-weight: bold; }
        .meta { color: #555; font-size: 11px; margin-top: 4px; }
        .fields { margin-top: 10px; font-size: 11px; color: #333; }
        .fields span { display: inline-block; margin-right: 24px; }
        .section-title { font-size: 14px; font-weight: bold; margin: 18px 0 8px; }
        .q { margin-bottom: 14px; }
        .q-head { font-weight: bold; }
        .q-points { color: #777; font-weight: normal; font-size: 10px; }
        .options { margin: 6px 0 0 14px; }
        .option { margin: 3px 0; }
        .answer-lines { margin-top: 6px; }
        .line { border-bottom: 1px solid #999; height: 18px; }
        .hint { color: #555; font-size: 10.5px; font-style: italic; margin: 2px 0 4px; }
        .passage { border: 1px solid #999; background: #fafafa; padding: 8px 10px; margin: 14px 0 10px; }
        .passage-title { font-weight: bold; font-size: 11px; margin-bottom: 4px; }
        .box { display: inline-block; border: 1px solid #555; width: 26px; height: 14px; vertical-align: middle; }
        table.match { width: 100%; }
        table.match td { border: none; vertical-align: top; padding: 2px 4px; }
    </style>
</head>
<body>
    @php
        $letters = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H'];
        $totalPoints = $set->questions->sum('points');
        $t = \App\Support\ExamLabels::for($set);
        // Always render in the teacher's chosen order with continuous numbering,
        // so questions number 1..N regardless of type and reordering is honored.
        $questions = $set->questions->values();
        // The language each question's inline code is coloured in, as on screen.
        $codeLangs = \App\Support\CodeLanguage::forQuestions($questions);
        // Variants are told apart on paper by their number (and the answer sheet's).
        $variants = $set->group_id ? \App\Models\QuestionSet::where('group_id', $set->group_id)->count() : 1;
    @endphp

    <div class="header">
        <img class="brand" src="{{ \App\Support\BrandAssets::markInkDataUri() }}" alt="">
        @if ($variants > 1)<div class="variant">{{ $t['variant'] }} {{ $set->variant_number }}</div>@endif
        <div class="title">{{ $set->title }}</div>
        <div class="meta">{{ $t['total_points'] }}: {{ $totalPoints }}</div>
        <div class="fields">
            <span>{{ $t['name'] }}: ______________________________</span>
            <span>{{ $t['date'] }}: ________________</span>
            <span>{{ $t['score'] }}: ______ / {{ $totalPoints }}</span>
        </div>
        <div class="clear"></div>
    </div>

    @php $passageRuns = \App\Support\Passages::runs($questions); @endphp
    @foreach ($questions as $i => $q)
            @php $lang = $codeLangs[$i] ?? null; @endphp
            @if (isset($passageRuns[$i]))
                <div class="passage">
                    <div class="passage-title">{{ \App\Support\ExamLabels::passageRange($t, $i + 1, $passageRuns[$i] + 1) }} {{ $t['passage_title'] }}</div>
                    {!! \App\Support\ExamMarkup::render($q->passage, $lang) !!}
                </div>
            @endif

            <div class="q">
                {{-- A question's text, its figure and its choices stay on one page. --}}
                <div class="keep">
                    <div class="q-head">{{ $i + 1 }}. {!! \App\Support\ExamMarkup::render($q->prompt, $lang) !!}
                        <span class="q-points">({{ $q->points }} {{ $t['points_short'] }})</span>
                    </div>

                    {{-- A Venn diagram to write in: printed large, with room in every part. --}}
                    @if ($q->figure && ($figure = \App\Support\FigureImages::html($q->figure, ! empty($q->meta['venn_input']) && ($q->figure['kind'] ?? null) === 'venn' ? 520 : \App\Support\FigureImages::DISPLAY_WIDTH)) !== '')
                        <div class="figure">{!! $figure !!}</div>
                    @endif

                @if ($q->type === 'mcq' || $q->type === 'true_false')
                    @if (! empty($q->option_figures))
                        {{-- Options that are figures: two per row, letter and caption above each. --}}
                        <table class="option-figures">
                            @foreach (array_chunk($q->options ?? [], 2, true) as $row)
                                <tr>
                                    @foreach ($row as $oi => $opt)
                                        <td>
                                            {{-- A bare "II" beside its letter only repeats it. --}}
                                            <div>{{ $letters[$oi] ?? ($oi + 1) }}.@unless (! empty($q->option_figures[$oi]) && preg_match('/^\s*[IVX]+\s*$/', $opt)) {!! \App\Support\ExamMarkup::render($opt, $lang) !!}@endunless</div>
                                            @if (! empty($q->option_figures[$oi]))
                                                {{-- Two to a row, each as large as its half of the line allows: its labels stay legible. --}}
                                                {!! \App\Support\FigureImages::html($q->option_figures[$oi], 300) !!}
                                            @endif
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </table>
                    @else
                        <div class="options">
                            @foreach (($q->options ?? []) as $oi => $opt)
                                <div class="option">{{ $letters[$oi] ?? ($oi + 1) }}. {!! \App\Support\ExamMarkup::render($opt, $lang) !!}</div>
                            @endforeach
                        </div>
                    @endif
                @endif
                </div>

                @if ($q->type === 'mcq' || $q->type === 'true_false')
                    {{-- Choices: above, with the question. --}}
                @elseif ($q->type === 'fill_blank')
                    {{-- Notes as the answer: written on the figure itself, no line. --}}
                    @unless (str_contains($q->prompt, '____') || !empty($q->meta['music_input']))
                        <div class="answer-lines"><div class="line"></div></div>
                    @endunless
                @elseif ($q->type === 'matching')
                    @php
                        $pairs = $q->options ?? [];
                        $shuffle = $q->shuffledIndexes(count($pairs));
                    @endphp
                    <div class="hint">{{ $t['match_hint'] }}</div>
                    <table class="match">
                        @foreach ($pairs as $pi => $pair)
                            <tr>
                                <td style="width: 55%;">{{ $pi + 1 }}. {!! \App\Support\ExamMarkup::render($pair['l'] ?? '', $lang) !!} <span class="box"></span></td>
                                <td>{{ $letters[$loop->index] ?? ($loop->index + 1) }}. {!! \App\Support\ExamMarkup::render($pairs[$shuffle[$pi]]['r'] ?? '', $lang) !!}</td>
                            </tr>
                        @endforeach
                    </table>
                @elseif ($q->type === 'ordering')
                    @php
                        $items = $q->options ?? [];
                        $shuffle = $q->shuffledIndexes(count($items));
                    @endphp
                    <div class="hint">{{ $t['order_hint'] }}</div>
                    <div class="options">
                        {{-- Lettered in this order, which the answer sheet's grid uses. --}}
                        @foreach ($shuffle as $di => $ci)
                            <div class="option"><span class="box"></span>&nbsp; {{ $letters[$di] ?? ($di + 1) }}. {!! \App\Support\ExamMarkup::render($items[$ci] ?? '', $lang) !!}</div>
                        @endforeach
                    </div>
                @elseif (! empty($q->meta['venn_input']) && ($q->figure['kind'] ?? null) === 'venn')
                    {{-- Written in the diagram's parts: no lines. --}}
                @else
                    <div class="answer-lines">
                        <div class="line"></div>
                        <div class="line"></div>
                        <div class="line"></div>
                    </div>
                @endif
            </div>
        @endforeach
</body>
</html>
