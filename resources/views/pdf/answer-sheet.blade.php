<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        {{-- Every position is in millimetres from the page corner (App\Support\SheetLayout); nothing flows. --}}
        @page { margin: 0; }
        body { margin: 0; font-family: 'DejaVu Sans', sans-serif; color: #111; }
        .page { position: relative; width: 210mm; height: 297mm; page-break-after: always; overflow: hidden; }
        .page:last-child { page-break-after: auto; }
        .abs { position: absolute; }
        .marker { position: absolute; background: #000; }
        .bubble { position: absolute; border: 0.3mm solid #333; border-radius: 50%; text-align: center; color: #9aa4b2; }
        .num { position: absolute; font-size: 8pt; font-weight: bold; text-align: right; }
        .small { font-size: 6.5pt; color: #555; }
        .box { position: absolute; border: 0.3mm solid #333; }
        .cell { position: absolute; border: 0.25mm solid #777; }
    </style>
</head>
<body>
@foreach ($sheets as $sheet)
    @php
        $layout = $layouts[$sheet->question_set_id];
        $variant = $variants[$sheet->question_set_id];
    @endphp
    @for ($page = 1; $page <= $layout['pages']; $page++)
        <div class="page">
            @foreach ($layout['markers'] as $m)
                <div class="marker" style="left: {{ $m['x'] - $layout['marker_size'] / 2 }}mm; top: {{ $m['y'] - $layout['marker_size'] / 2 }}mm; width: {{ $layout['marker_size'] }}mm; height: {{ $layout['marker_size'] }}mm;"></div>
            @endforeach
            <img class="abs" src="{{ $qr($sheet, $page) }}" style="left: {{ $layout['qr']['x'] }}mm; top: {{ $layout['qr']['y'] }}mm; width: {{ $layout['qr']['size'] }}mm; height: {{ $layout['qr']['size'] }}mm;" alt="">

            {{-- Heading: the test, its variant (large: neighbours write different ones), the sheet's number. --}}
            <div class="abs" style="left: 18mm; top: 17mm; width: 120mm; font-size: 11pt; font-weight: bold;">{{ $t['sheet_title'] }} · {{ $title }}</div>
            <div class="abs small" style="left: 18mm; top: 23mm; width: 140mm;">{{ $t['sheet_hint'] }}</div>
            <div class="abs" style="left: 128mm; top: 27mm; width: 34mm; text-align: right; font-size: 16pt; font-weight: bold;">{{ $t['variant'] }} {{ $variant }}</div>
            <div class="abs small" style="left: 128mm; top: 35mm; width: 34mm; text-align: right;">№ {{ $sheet->number }}@if ($layout['pages'] > 1) · {{ $t['sheet_page'] }} {{ $page }}/{{ $layout['pages'] }}@endif</div>

            @if ($page === 1)
                @php $nb = $layout['name_box']; @endphp
                <div class="abs small" style="left: {{ $nb['x'] }}mm; top: {{ $nb['y'] - 3.2 }}mm;">{{ $t['name'] }}</div>
                <div class="box" style="left: {{ $nb['x'] }}mm; top: {{ $nb['y'] }}mm; width: {{ $nb['w'] }}mm; height: {{ $nb['h'] }}mm;"></div>
                @if ($sheet->student_name)
                    <div class="abs" style="left: {{ $nb['x'] + 2 }}mm; top: {{ $nb['y'] + 3 }}mm; font-size: 12pt;">{{ $sheet->student_name }}</div>
                @endif
                <div class="abs small" style="left: 122mm; top: {{ $nb['y'] - 3.2 }}mm;">{{ $t['sheet_class'] }}</div>
                <div class="box" style="left: 122mm; top: {{ $nb['y'] }}mm; width: 18mm; height: {{ $nb['h'] }}mm;"></div>
            @endif

            @foreach ($layout['blocks'] as $b)
                @continue($b['page'] !== $page)
                @if ($b['type'] === 'write')
                    <div class="box" style="left: {{ $b['x'] }}mm; top: {{ $b['y'] }}mm; width: {{ $b['w'] }}mm; height: {{ $b['h'] }}mm;"></div>
                    <div class="abs" style="left: {{ $b['x'] + 1.5 }}mm; top: {{ $b['y'] + 1 }}mm; font-size: 8pt; font-weight: bold;">{{ $b['n'] }}.</div>
                @else
                    <div class="num" style="left: {{ $b['x'] - 2 }}mm; top: {{ $b['y'] + 1.6 }}mm; width: 8mm;">{{ $b['n'] }}.</div>
                    @if ($b['type'] === 'grid')
                        {{-- Letters over the columns, the item's number before each row. --}}
                        @foreach ($b['fields'][0]['bubbles'] as $bub)
                            <div class="abs small" style="left: {{ $bub['x'] - 2 }}mm; top: {{ $b['y'] + 2 }}mm; width: 4mm; text-align: center; font-weight: bold;">{{ $bub['label'] }}</div>
                        @endforeach
                        @foreach ($b['fields'] as $f)
                            <div class="abs small" style="left: {{ $b['x'] + 2 }}mm; top: {{ $f['bubbles'][0]['y'] - 1.6 }}mm; width: 5mm; text-align: right;">{{ $f['label'] }}</div>
                        @endforeach
                    @elseif ($b['type'] === 'digits')
                        @foreach ($b['fields'] as $f)
                            <div class="cell" style="left: {{ $f['bubbles'][0]['x'] - 2.6 }}mm; top: {{ $b['y'] + 6 }}mm; width: 5.2mm; height: 6mm;"></div>
                        @endforeach
                    @endif
                    @foreach ($b['fields'] as $f)
                        @foreach ($f['bubbles'] as $bub)
                            <div class="bubble" style="left: {{ $bub['x'] - $bub['r'] }}mm; top: {{ $bub['y'] - $bub['r'] }}mm; width: {{ 2 * $bub['r'] }}mm; height: {{ 2 * $bub['r'] }}mm;"></div>
                            {{-- The letter on its own, centred by hand: dompdf sets text low in a line box. --}}
                            <div class="abs" style="left: {{ $bub['x'] - $bub['r'] }}mm; top: {{ $bub['y'] - 1.2 }}mm; width: {{ 2 * $bub['r'] }}mm; text-align: center; font-size: {{ $bub['r'] > 2.2 ? 6 : 5.5 }}pt; line-height: 1; color: #9aa4b2;">{{ $bub['label'] }}</div>
                        @endforeach
                    @endforeach
                @endif
            @endforeach
        </div>
    @endfor
@endforeach
</body>
</html>
