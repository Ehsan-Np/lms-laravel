<!doctype html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow,noarchive">
    <title>@yield('title', 'راه‌اندازی مدرسه‌یار')</title>
    <link rel="stylesheet" href="{{ asset('fonts/builtin/faces.css') }}">
    <style>
        :root{color-scheme:light;--ink:#172033;--muted:#65718a;--line:#e2e8f0;--brand:#2463eb;--ok:#087f5b;--bad:#b42318;--paper:#fff;--bg:#f3f6fb}
        *{box-sizing:border-box}body{margin:0;background:radial-gradient(circle at 15% 0,#e2ebff 0,transparent 35%),var(--bg);font-family:"Arad",sans-serif;color:var(--ink);line-height:1.8}
        .shell{width:min(760px,calc(100% - 28px));margin:38px auto 64px}.brand{display:flex;align-items:center;gap:12px;margin:0 0 18px;font-weight:800;font-size:18px}.mark{display:grid;place-items:center;width:42px;height:42px;border-radius:14px;color:white;background:linear-gradient(135deg,#2463eb,#19a1a8);box-shadow:0 8px 18px #2463eb30}
        .card{background:var(--paper);border:1px solid #e9eef6;border-radius:22px;padding:clamp(20px,5vw,38px);box-shadow:0 20px 55px #1c2c4b0c}.eyebrow{font-size:12px;color:var(--brand);font-weight:700;margin:0 0 4px}h1{font-size:clamp(24px,5vw,32px);line-height:1.4;margin:0 0 10px}h2{font-size:19px;margin:24px 0 8px}p{margin:8px 0;color:var(--muted)}.steps{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;margin:20px 0 28px}.step{font-size:12px;padding:9px 11px;border-radius:999px;background:#f1f4f9;color:#778198;text-align:center}.step.active{background:#e7efff;color:#1d4ed8;font-weight:700}.step.done{background:#e7f7f1;color:var(--ok)}
        .checks{display:grid;gap:8px;margin:18px 0}.check{display:flex;justify-content:space-between;gap:16px;padding:10px 13px;border:1px solid var(--line);border-radius:12px}.check strong{font-size:14px}.check small{color:var(--muted)}.ok{color:var(--ok)}.bad{color:var(--bad)}.optional{color:var(--muted)}
        .grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}.field{display:grid;gap:5px;margin:12px 0}.field.full{grid-column:1/-1}label{font-weight:700;font-size:13px}input,select{font:inherit;color:var(--ink);width:100%;padding:12px 13px;border:1px solid #cdd6e4;border-radius:11px;background:white;outline:none}input:focus,select:focus{border-color:var(--brand);box-shadow:0 0 0 3px #2463eb1a}input[type=password]{direction:ltr;text-align:left}input[dir=ltr]{text-align:left}.help{font-size:12px;color:var(--muted);margin-top:0}.notice{padding:13px 15px;border-radius:12px;background:#eef5ff;border:1px solid #d7e6ff;color:#29466e;margin:16px 0}.warning{background:#fff7e6;border-color:#ffe0a3;color:#76510d}.errors{background:#fff0ef;border:1px solid #ffd0cc;color:#8e1b13;border-radius:12px;padding:12px 18px;margin:16px 0}.errors ul{margin:4px 0;padding-right:18px}.actions{display:flex;gap:10px;align-items:center;justify-content:space-between;margin-top:24px}.btn{border:0;border-radius:12px;padding:12px 20px;background:var(--brand);color:white;font:inherit;font-weight:700;text-decoration:none;cursor:pointer;display:inline-flex;justify-content:center;align-items:center;min-height:48px}.btn:hover{background:#194fc6}.btn:disabled{background:#9aa8c0;cursor:not-allowed}.back{color:var(--muted);text-decoration:none}.small{font-size:12px}.complete{font-size:52px;color:var(--ok);line-height:1}.footer{text-align:center;color:#8993a5;font-size:12px;margin-top:16px}
        @media(max-width:560px){.grid{grid-template-columns:1fr}.field.full{grid-column:auto}.steps{gap:4px}.step{font-size:11px;padding:8px 4px}.actions{align-items:stretch;flex-direction:column-reverse}.btn{width:100%}.shell{margin-top:18px}}
    </style>
</head>
<body>
<div class="shell">
    <div class="brand"><span class="mark">ش</span><span>راه‌اندازی مدرسه‌یار</span></div>
    <main class="card">
        <div class="steps" aria-label="مراحل نصب">
            <div class="step @if(($step ?? 1) === 1) active @elseif(($step ?? 1) > 1) done @endif">۱. بررسی سیستم</div>
            <div class="step @if(($step ?? 1) === 2) active @elseif(($step ?? 1) > 2) done @endif">۲. پایگاه‌داده</div>
            <div class="step @if(($step ?? 1) >= 3) active @endif">۳. مدیر و مدرسه</div>
        </div>
        @yield('content')
    </main>
    <div class="footer">نسخهٔ {{ config('app.version') }} · اطلاعات نصب فقط برای راه‌اندازی ذخیره می‌شوند؛ گذرواژه در فرم یا session نگهداری نمی‌شود.</div>
</div>
</body>
</html>
