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
        $mcq = $set->questions->where('type', 'mcq')->values();
        $open = $set->questions->where('type', 'open')->values();
        $letters = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H'];
    @endphp

    <div class="header">
        <div class="title">{{ $set->title }} <span class="badge">ANSWER KEY</span></div>
        <div class="meta">Language: {{ $set->language }}</div>
    </div>

    @if ($mcq->isNotEmpty())
        <div class="section-title">Part A — Multiple Choice</div>
        @foreach ($mcq as $i => $q)
            @php
                $options = $q->options ?? [];
                $correctIndex = array_search($q->answer, $options, true);
                $letter = $correctIndex !== false ? ($letters[$correctIndex] ?? ($correctIndex + 1)) : null;
            @endphp
            <div class="q">
                <div class="q-head">{{ $i + 1 }}. {{ $q->prompt }}</div>
                <div class="answer">
                    <span class="label">Answer:</span>
                    @if ($letter){{ $letter }}. @endif{{ $q->answer }}
                </div>
                @if ($q->explanation)
                    <div class="explanation">{{ $q->explanation }}</div>
                @endif
            </div>
        @endforeach
    @endif

    @if ($open->isNotEmpty())
        <div class="section-title">Part B — Open Questions</div>
        @foreach ($open as $i => $q)
            <div class="q">
                <div class="q-head">{{ $i + 1 }}. {{ $q->prompt }}</div>
                <div class="answer"><span class="label">Model answer:</span> {{ $q->answer }}</div>
                @if ($q->explanation)
                    <div class="explanation">{{ $q->explanation }}</div>
                @endif
            </div>
        @endforeach
    @endif
</body>
</html>
