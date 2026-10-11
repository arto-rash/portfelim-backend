<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        * { font-family: DejaVu Sans, sans-serif; }
        body { font-size: 13px; color: #111; line-height: 1.8; }
        /* Formulas size and align themselves (MathImages::tag). */
        sup, sub { font-size: 0.75em; }
        h1 { font-size: 18px; margin: 16px 0 8px; }
        h2 { font-size: 15px; margin: 14px 0 6px; }
        h3, h4 { font-size: 13.5px; margin: 12px 0 4px; }
        ul { list-style: disc; padding-left: 18px; margin: 3px 0; }
        ol { list-style: decimal; padding-left: 18px; margin: 3px 0; }
        blockquote { border-left: 3px solid #999; padding-left: 8px; color: #555; margin: 4px 0; }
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
        .meta { color: #555; font-size: 11px; margin-top: 4px; }
    </style>
</head>
<body>
    <div class="header">
        <img class="brand" src="{{ \App\Support\BrandAssets::markInkDataUri() }}" alt="">
        <div class="title">{{ $material->title }}</div>
        <div class="meta">{{ config('app.name') }}</div>
        <div class="clear"></div>
    </div>

    {!! $html !!}
</body>
</html>
