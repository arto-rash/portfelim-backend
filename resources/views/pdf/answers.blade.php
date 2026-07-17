<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        * { font-family: DejaVu Sans, sans-serif; }
        body { font-size: 13.5px; color: #111; line-height: 1.8; }
        img.math { vertical-align: -0.7em; }
        sup, sub { font-size: 0.75em; }
        ul { list-style: disc; padding-left: 18px; margin: 3px 0; }
        ol { list-style: decimal; padding-left: 18px; margin: 3px 0; }
        blockquote { border-left: 3px solid #999; padding-left: 8px; color: #555; margin: 4px 0; }
        code { background: #f1f1f1; padding: 0 2px; font-family: monospace; }
        pre { background: #f1f1f1; padding: 6px; }
        table { border-collapse: collapse; margin: 4px 0; }
        td, th { border: 1px solid #888; padding: 2px 6px; }
        th { background: #f1f1f1; }
        a { color: #3730a3; }
        hr { border: none; border-top: 1px solid #999; }
        .header { border-bottom: 2px solid #222; padding-bottom: 10px; margin-bottom: 18px; }
        .title { font-size: 20px; font-weight: bold; }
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
        $questions = $set->questions->values();
        $legacy = $questions->every(fn ($q) => in_array($q->type, ['mcq', 'open'], true) && empty($q->passage));
        $mcq = $questions->where('type', 'mcq')->values();
        $open = $questions->where('type', 'open')->values();
    @endphp

    <div class="header">
        <div class="title">{{ $set->title }} <span class="badge">{{ $t['answer_key'] }}</span></div>
    </div>

    @if ($legacy)
        @if ($mcq->isNotEmpty())
            <div class="section-title">{{ $t['part_mcq'] }}</div>
            @foreach ($mcq as $i => $q)
                @php
                    $options = $q->options ?? [];
                    $correctIndex = array_search($q->answer, $options, true);
                    $letter = $correctIndex !== false ? ($letters[$correctIndex] ?? ($correctIndex + 1)) : null;
                @endphp
                <div class="q">
                    <div class="q-head">{{ $i + 1 }}. {!! \App\Support\ExamMarkup::render($q->prompt) !!}</div>
                    <div class="answer">
                        <span class="label">{{ $t['answer'] }}:</span>
                        @if ($letter){{ $letter }}. @endif{!! \App\Support\ExamMarkup::render($q->answer) !!}
                    </div>
                    @if ($q->explanation)
                        <div class="explanation">{!! \App\Support\ExamMarkup::render($q->explanation) !!}</div>
                    @endif
                </div>
            @endforeach
        @endif

        @if ($open->isNotEmpty())
            <div class="section-title">{{ $t['part_open'] }}</div>
            @foreach ($open as $i => $q)
                <div class="q">
                    <div class="q-head">{{ $i + 1 }}. {!! \App\Support\ExamMarkup::render($q->prompt) !!}</div>
                    <div class="answer"><span class="label">{{ $t['model_answer'] }}:</span> {!! \App\Support\ExamMarkup::render($q->answer) !!}</div>
                    @if ($q->explanation)
                        <div class="explanation">{!! \App\Support\ExamMarkup::render($q->explanation) !!}</div>
                    @endif
                </div>
            @endforeach
        @endif
    @else
        @foreach ($questions as $i => $q)
            <div class="q">
                <div class="q-head">{{ $i + 1 }}. {!! \App\Support\ExamMarkup::render($q->prompt) !!}</div>

                @if ($q->type === 'mcq' || $q->type === 'true_false')
                    @php
                        $options = $q->options ?? [];
                        $correctIndex = array_search($q->answer, $options, true);
                        $letter = $correctIndex !== false ? ($letters[$correctIndex] ?? ($correctIndex + 1)) : null;
                    @endphp
                    <div class="answer">
                        <span class="label">{{ $t['answer'] }}:</span>
                        @if ($letter){{ $letter }}. @endif{!! \App\Support\ExamMarkup::render($q->answer) !!}
                    </div>
                @elseif ($q->type === 'fill_blank')
                    <div class="answer">
                        <span class="label">{{ $t['answer'] }}:</span> {!! \App\Support\ExamMarkup::render($q->answer) !!}
                        @if (!empty($q->meta['accept']))
                            <span class="explanation">({{ $t['accepted'] }}: {{ implode(', ', $q->meta['accept']) }})</span>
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
                            @foreach ($pairs as $pair){!! \App\Support\ExamMarkup::render($pair['l'] ?? '') !!} → {!! \App\Support\ExamMarkup::render($pair['r'] ?? '') !!}@if (! $loop->last); @endif
                            @endforeach
                        </div>
                    </div>
                @elseif ($q->type === 'ordering')
                    <div class="answer">
                        <span class="label">{{ $t['answer'] }}:</span>
                        @foreach (($q->options ?? []) as $oi => $item)
                            {{ $oi + 1 }}. {!! \App\Support\ExamMarkup::render($item) !!}@if (! $loop->last) → @endif
                        @endforeach
                    </div>
                @else
                    <div class="answer"><span class="label">{{ $t['model_answer'] }}:</span> {!! \App\Support\ExamMarkup::render($q->answer) !!}</div>
                @endif

                @if ($q->explanation)
                    <div class="explanation">{!! \App\Support\ExamMarkup::render($q->explanation) !!}</div>
                @endif
                @php $metaLine = \App\Support\ExamLabels::metaLine($q->meta, $t); @endphp
                @if ($metaLine !== '')
                    <div class="explanation">{{ $metaLine }}</div>
                @endif
            </div>
        @endforeach
    @endif
</body>
</html>
