{{--
    The one HTML page this API serves. It used to be Laravel's default splash,
    which is a poor thing to find sitting on api.jabish.az.

    Everything is inline – mark, favicon, styles. The API has no asset pipeline
    (the @vite block the default page carried never had a build to point at) and
    this page must not give it one. The mark is the primary violet build: light
    ground, so the knockouts stay white.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ config('app.name', 'Jabish') }} API</title>
    <link rel="icon" type="image/svg+xml" href="data:image/svg+xml,%3Csvg%20xmlns%3D%27http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%27%20viewBox%3D%270%200%2064%2064%27%20fill%3D%27none%27%3E%3Ccircle%20cx%3D%2716.5%27%20cy%3D%2722%27%20r%3D%2710.5%27%20stroke%3D%27%234F36DD%27%20stroke-width%3D%274.4%27%2F%3E%3Ccircle%20cx%3D%2747.5%27%20cy%3D%2722%27%20r%3D%2710.5%27%20stroke%3D%27%234F36DD%27%20stroke-width%3D%274.4%27%2F%3E%3Cpath%20d%3D%27M26.5%2017.5%20C29.5%2015.2%2C%2034.5%2015.2%2C%2037.5%2017.5%27%20stroke%3D%27%234F36DD%27%20stroke-width%3D%274%27%20stroke-linecap%3D%27round%27%2F%3E%3Crect%20x%3D%2727.6%27%20y%3D%2741%27%20width%3D%278.8%27%20height%3D%2714%27%20rx%3D%271.6%27%20fill%3D%27%234F36DD%27%2F%3E%3C%2Fsvg%3E">
    <style>
        :root { color-scheme: light dark; }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100dvh;
            display: grid;
            place-items: center;
            padding: 24px;
            font: 15px/1.6 ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif;
            color: #0F1121;
            background: #F6F4FF;
        }
        .card { text-align: center; max-width: 26rem; }
        .mark { width: 72px; height: 72px; }
        h1 { margin: 20px 0 8px; font-size: 1.3rem; letter-spacing: -0.02em; }
        p { margin: 0; color: #4a4a63; }
        a {
            display: inline-block;
            margin-top: 24px;
            padding: 10px 20px;
            border-radius: 10px;
            background: #4F36DD;
            color: #fff;
            font-weight: 600;
            text-decoration: none;
        }
        a:hover { background: #4229c4; }
        @media (prefers-color-scheme: dark) {
            body { color: #F6F4FF; background: #0F1121; }
            p { color: #a5a5c0; }
        }
    </style>
</head>
<body>
    <div class="card">
        <svg class="mark" viewBox="0 0 64 64" fill="none" role="img" aria-label="{{ config('app.name', 'Jabish') }}">
            <circle cx="17" cy="22" r="10" stroke="#4F36DD" stroke-width="1.9"/>
            <circle cx="47" cy="22" r="10" stroke="#4F36DD" stroke-width="1.9"/>
            <path d="M26.7 18 C29.5 15.8, 34.5 15.8, 37.3 18" stroke="#4F36DD" stroke-width="1.9" stroke-linecap="round"/>
            <path d="M7 21.5 L1.8 20.8" stroke="#4F36DD" stroke-width="1.9" stroke-linecap="round"/>
            <path d="M57 21.5 L62.2 20.8" stroke="#4F36DD" stroke-width="1.9" stroke-linecap="round"/>
            <rect x="29.2" y="42" width="5.6" height="12" rx="0.8" fill="#4F36DD"/>
        </svg>
        <h1>{{ config('app.name', 'Jabish') }} API</h1>
        <p>Bu ünvan API xidmətidir – burada baxmalı bir şey yoxdur.</p>
        @php
            // First entry of the CORS allow-list is the canonical front end.
            $app = trim(explode(',', (string) env('FRONTEND_URL', 'https://app.jabish.az'))[0]);
        @endphp
        <a href="{{ rtrim($app, '/') }}">Jabishə keç</a>
    </div>
</body>
</html>
