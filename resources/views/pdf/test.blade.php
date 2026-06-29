<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        * { font-family: DejaVu Sans, sans-serif; }
        body { font-size: 13.5px; color: #111; line-height: 1.5; }
        img.math { height: 16px; vertical-align: -0.25em; }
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
    </style>
</head>
<body>
    @php
        $mcq = $set->questions->where('type', 'mcq')->values();
        $open = $set->questions->where('type', 'open')->values();
        $letters = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H'];
        $totalPoints = $set->questions->sum('points');
        $t = \App\Support\ExamLabels::for($set);
    @endphp

    <div class="header">
        <div class="title">{{ $set->title }}</div>
        <div class="meta">{{ $t['total_points'] }}: {{ $totalPoints }}</div>
        <div class="fields">
            <span>{{ $t['name'] }}: ______________________________</span>
            <span>{{ $t['date'] }}: ________________</span>
            <span>{{ $t['score'] }}: ______ / {{ $totalPoints }}</span>
        </div>
    </div>

    @if ($mcq->isNotEmpty())
        <div class="section-title">{{ $t['part_mcq'] }}</div>
        @foreach ($mcq as $i => $q)
            <div class="q">
                <div class="q-head">{{ $i + 1 }}. {!! \App\Support\ExamMarkup::render($q->prompt) !!}
                    <span class="q-points">({{ $q->points }} {{ $t['points_short'] }})</span>
                </div>
                <div class="options">
                    @foreach (($q->options ?? []) as $oi => $opt)
                        <div class="option">{{ $letters[$oi] ?? ($oi + 1) }}. {!! \App\Support\ExamMarkup::render($opt) !!}</div>
                    @endforeach
                </div>
            </div>
        @endforeach
    @endif

    @if ($open->isNotEmpty())
        <div class="section-title">{{ $t['part_open'] }}</div>
        @foreach ($open as $i => $q)
            <div class="q">
                <div class="q-head">{{ $i + 1 }}. {!! \App\Support\ExamMarkup::render($q->prompt) !!}
                    <span class="q-points">({{ $q->points }} {{ $t['points_short'] }})</span>
                </div>
                <div class="answer-lines">
                    <div class="line"></div>
                    <div class="line"></div>
                    <div class="line"></div>
                </div>
            </div>
        @endforeach
    @endif
</body>
</html>
