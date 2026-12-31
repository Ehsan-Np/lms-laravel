<!doctype html>
<html lang="fa" dir="rtl">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover"><meta name="referrer" content="no-referrer">
  <meta name="app-base-path" content="{{ rtrim(request()->getBaseUrl(), '/') }}"><title>{{ config('app.name') }}</title>
  <link rel="stylesheet" href="{{ asset('fonts/builtin/faces.css') }}">
  @viteReactRefresh
  @vite('resources/js/main.tsx')
</head>
<body><div id="root"></div></body>
</html>
