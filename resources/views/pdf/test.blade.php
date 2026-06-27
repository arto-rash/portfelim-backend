<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        * { font-family: DejaVu Sans, sans-serif; }
        body { font-size: 12px; color: #111; line-height: 1.5; }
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
    @endphp

    <div class="header">
        <div class="title">{{ $set->title }}</div>
        <div class="meta">Language: {{ $set->language }} &nbsp;•&nbsp; Total points: {{ $totalPoints }}</div>
        <div class="fields">
            <span>Name: ______________________________</span>
            <span>Date: ________________</span>
            <span>Score: ______ / {{ $totalPoints }}</span>
        </div>
    </div>

    @if ($mcq->isNotEmpty())
        <div class="section-title">Part A — Multiple Choice</div>
        @foreach ($mcq as $i => $q)
            <div class="q">
                <div class="q-head">{{ $i + 1 }}. {{ $q->prompt }}
                    <span class="q-points">({{ $q->points }} pt)</span>
                </div>
                <div class="options">
                    @foreach (($q->options ?? []) as $oi => $opt)
                        <div class="option">{{ $letters[$oi] ?? ($oi + 1) }}. {{ $opt }}</div>
                    @endforeach
                </div>
            </div>
        @endforeach
    @endif

    @if ($open->isNotEmpty())
        <div class="section-title">Part B — Open Questions</div>
        @foreach ($open as $i => $q)
            <div class="q">
                <div class="q-head">{{ $i + 1 }}. {{ $q->prompt }}
                    <span class="q-points">({{ $q->points }} pt)</span>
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
