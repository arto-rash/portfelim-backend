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
        .brand { float: right; height: 30px; margin-left: 12px; }
        .clear { clear: both; }
        .title { font-size: 20px; font-weight: bold; }
        /* Told apart on paper at a glance: the variant boxed, top right. */
        .variant { float: right; border: 2px solid #222; border-radius: 6px; padding: 3px 10px; margin-left: 12px; font-size: 16px; font-weight: bold; }
        .meta { color: #555; font-size: 11px; margin-top: 4px; }
        .badge { display: inline-block; background: #fde68a; padding: 2px 8px; border-radius: 4px; font-size: 11px; }
        .section-title { font-size: 14px; font-weight: bold; margin: 18px 0 8px; }
        .q { margin-bottom: 12px; }
        .q-head { font-weight: bold; }
        .answer { margin-top: 3px; color: #166534; }
        .answer .label { color: #111; font-weight: bold; }
        .explanation { margin-top: 2px; color: #555; font-size: 11px; font-style: italic; }
    </style>
</head>
<body>
    @php
        $letters = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H'];
        $t = \App\Support\ExamLabels::for($set);
        // Continuous numbering in the teacher's chosen order (see test.blade).
        $questions = $set->questions->values();
        // The language each question's inline code is coloured in, as on screen.
        $codeLangs = \App\Support\CodeLanguage::forQuestions($questions);
        $variants = $set->group_id ? \App\Models\QuestionSet::where('group_id', $set->group_id)->count() : 1;
    @endphp

    <div class="header">
        <img class="brand" src="{{ \App\Support\BrandAssets::markInkDataUri() }}" alt="">
        @if ($variants > 1)<div class="variant">{{ $t['variant'] }} {{ $set->variant_number }}</div>@endif
        <div class="title">{{ $set->title }} <span class="badge">{{ $t['answer_key'] }}</span></div>
        <div class="clear"></div>
    </div>

    @foreach ($questions as $i => $q)
            @php $lang = $codeLangs[$i] ?? null; @endphp
            <div class="q">
                {{-- A question's text and its figure stay on one page. --}}
                <div class="keep">
                    <div class="q-head">{{ $i + 1 }}. {!! \App\Support\ExamMarkup::render($q->prompt, $lang) !!}</div>

                    @if ($q->figure && ($figure = \App\Support\FigureImages::html($q->figure)) !== '')
                        <div class="figure">{!! $figure !!}</div>
                    @endif
                </div>

                @if ($q->type === 'mcq' || $q->type === 'true_false')
                    @php
                        $options = $q->options ?? [];
                        $correctIndex = array_search($q->answer, $options, true);
                        $letter = $correctIndex !== false ? ($letters[$correctIndex] ?? ($correctIndex + 1)) : null;
                    @endphp
                    <div class="answer">
                        <span class="label">{{ $t['answer'] }}:</span>
                        @if ($letter){{ $letter }}. @endif{!! \App\Support\ExamMarkup::render($q->answer, $lang) !!}
                    </div>
                @elseif ($q->type === 'fill_blank' && !empty($q->meta['music_input']))
                    {{-- Notes as the answer: named, and drawn on the question's figure. --}}
                    <div class="answer">
                        <span class="label">{{ $t['answer'] }}:</span> {{ \App\Support\MusicMath::answerLabel($q->meta['music_input'], $q->answer, ($q->figure['names'] ?? null) === 'letters' ? 'letters' : 'solfege', $q->figure['lang'] ?? 'az') }}
                    </div>
                    @if (($keyFigure = \App\Support\MusicMath::withAnswer($q->figure, $q->meta['music_input'], $q->answer)) && ($keyImage = \App\Support\FigureImages::html($keyFigure, 300)) !== '')
                        <div>{!! $keyImage !!}</div>
                    @endif
                @elseif ($q->type === 'fill_blank')
                    <div class="answer">
                        <span class="label">{{ $t['answer'] }}:</span> {!! \App\Support\ExamMarkup::render($q->answer, $lang) !!}
                        @if (!empty($q->meta['accept']))
                            <span class="explanation">({{ $t['accepted'] }}: {!! \App\Services\ExamExport::acceptedHtml((array) $q->meta['accept'], $lang) !!})</span>
                        @endif
                    </div>
                @elseif ($q->type === 'matching')
                    @php
                        $pairs = $q->options ?? [];
                        $shuffle = $q->shuffledIndexes(count($pairs));
                        // Correct letter for left row i = display position of right item i.
                        $displayOf = array_flip($shuffle);
                    @endphp
                    <div class="answer">
                        <span class="label">{{ $t['answer'] }}:</span>
                        @foreach ($pairs as $pi => $pair)
                            {{ $pi + 1 }}–{{ $letters[$displayOf[$pi] ?? $pi] ?? '?' }}@if (! $loop->last), @endif
                        @endforeach
                        <div class="explanation">
                            @foreach ($pairs as $pair){!! \App\Support\ExamMarkup::render($pair['l'] ?? '', $lang) !!} → {!! \App\Support\ExamMarkup::render($pair['r'] ?? '', $lang) !!}@if (! $loop->last); @endif
                            @endforeach
                        </div>
                    </div>
                @elseif ($q->type === 'ordering')
                    <div class="answer">
                        <span class="label">{{ $t['answer'] }}:</span>
                        {{-- With the letter each item has on the test (its shuffled place). --}}
                        @php $shown = array_flip($q->shuffledIndexes(count($q->options ?? []))); @endphp
                        @foreach (($q->options ?? []) as $oi => $item)
                            {{ $oi + 1 }}. ({{ $letters[$shown[$oi]] ?? '?' }}) {!! \App\Support\ExamMarkup::render($item, $lang) !!}@if (! $loop->last) → @endif
                        @endforeach
                    </div>
                @elseif (! empty($q->meta['venn_input']) && ($q->figure['kind'] ?? null) === 'venn')
                    {{-- The model answer written into the diagram's parts, and in words. --}}
                    @if (($keyFigure = \App\Support\VennMath::withAnswer($q->figure, $q->meta['venn_key'] ?? [])) && ($keyImage = \App\Support\FigureImages::html($keyFigure, 460)) !== '')
                        <div class="figure">{!! $keyImage !!}</div>
                    @endif
                    <div class="answer"><span class="label">{{ $t['model_answer'] }}:</span> {!! nl2br(e($q->answer)) !!}</div>
                @else
                    <div class="answer"><span class="label">{{ $t['model_answer'] }}:</span> {!! \App\Support\ExamMarkup::render($q->answer, $lang) !!}</div>
                @endif

                @if ($q->answer_figure && ($answerFigure = \App\Support\FigureImages::html($q->answer_figure, 300)) !== '')
                    <div class="figure">{!! $answerFigure !!}</div>
                @endif
                @if ($q->explanation)
                    <div class="explanation">{!! \App\Support\ExamMarkup::render($q->explanation, $lang) !!}</div>
                @endif
                @php $metaLine = \App\Support\ExamLabels::metaLine($q->meta, $t); @endphp
                @if ($metaLine !== '')
                    <div class="explanation">{{ $metaLine }}</div>
                @endif
            </div>
        @endforeach
</body>
</html>
