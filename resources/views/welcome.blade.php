{{--
    The one HTML page this API serves. It used to be Laravel's default splash,
    which is a poor thing to find sitting on api.portfelim.com.

    Everything is inline — mark, favicon, styles. The API has no asset pipeline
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
    <title>{{ config('app.name', 'Portfelim') }} API</title>
    <link rel="icon" type="image/svg+xml" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 64 64' fill='none'%3E%3Cpath d='M24.5 22.5v-2.5a4.5 4.5 0 0 1 4.5-4.5h6a4.5 4.5 0 0 1 4.5 4.5v2.5' stroke='%234F36DD' stroke-width='5.5' stroke-linejoin='round'/%3E%3Crect x='7' y='22.5' width='50' height='31' rx='7' fill='%234F36DD'/%3E%3Ccircle cx='22.5' cy='34' r='5.6' fill='%23fff'/%3E%3Cpath d='M36 34h9.5' stroke='%23fff' stroke-width='5.2' stroke-linecap='round'/%3E%3Cpath d='M23 43.5c4.5 5 13.5 5 18 0' stroke='%23fff' stroke-width='5.2' stroke-linecap='round'/%3E%3C/svg%3E">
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
        <svg class="mark" viewBox="0 0 64 64" fill="none" role="img" aria-label="{{ config('app.name', 'Portfelim') }}">
            <path d="M25 22.75v-2.5a4 4 0 0 1 4-4h6a4 4 0 0 1 4 4v2.5" stroke="#4F36DD" stroke-width="4.5" stroke-linejoin="round"/>
            <rect x="8" y="22.75" width="48" height="30" rx="7" fill="#4F36DD"/>
            <circle cx="23" cy="33.75" r="4.5" fill="#FFFFFF"/>
            <path d="M37 33.75h8" stroke="#FFFFFF" stroke-width="4" stroke-linecap="round"/>
            <path d="M24 42.75c4 4.5 12 4.5 16 0" stroke="#FFFFFF" stroke-width="4" stroke-linecap="round"/>
        </svg>
        <h1>{{ config('app.name', 'Portfelim') }} API</h1>
        <p>Bu ünvan API xidmətidir — burada baxmalı bir şey yoxdur.</p>
        @php
            // First entry of the CORS allow-list is the canonical front end.
            $app = trim(explode(',', (string) env('FRONTEND_URL', 'https://app.portfelim.com'))[0]);
        @endphp
        <a href="{{ rtrim($app, '/') }}">Portfelim-ə keç</a>
    </div>
</body>
</html>
