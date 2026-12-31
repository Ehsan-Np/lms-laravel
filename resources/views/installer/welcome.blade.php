@extends('installer.layout', ['step' => 1])
@section('title', 'بررسی پیش‌نیازها | راه‌اندازی مدرسه‌یار')
@section('content')
    <p class="eyebrow">مرحلهٔ اول از سه</p>
    <h1>بیایید مدرسه‌یار را راه‌اندازی کنیم</h1>
    <p>این راهنما در چند دقیقه اتصال پایگاه‌داده را بررسی می‌کند، ساختار خالی را نصب می‌کند و مدیر سامانه و مدرسهٔ نخست را می‌سازد.</p>
    <div class="notice warning"><strong>ایمنی:</strong> برای نصب تازه از یک پایگاه‌دادهٔ خالی استفاده کنید. نصب‌کننده هیچ جدول یا داده‌ای را حذف نمی‌کند و ارتقای نسخهٔ موجود از این صفحه انجام نمی‌شود.</div>
    <div class="checks">
        @foreach($checks['items'] as $item)
            <div class="check"><div><strong>{{ $item['label'] }}</strong><br><small>{{ $item['detail'] }}</small></div><strong class="{{ !empty($item['optional']) ? 'optional' : ($item['ok'] ? 'ok' : 'bad') }}">{{ !empty($item['optional']) ? 'اختیاری' : ($item['ok'] ? 'آماده' : 'نیازمند بررسی') }}</strong></div>
        @endforeach
    </div>
    @if($environmentManaged)
        <div class="notice">به‌نظر می‌رسد secretهای محیط (مانند Docker Compose) مدیریت می‌شوند. در گام بعد، تنظیم پایگاه‌دادهٔ موجود فقط بررسی می‌شود و این صفحه گذرواژه‌ها یا فایل‌های secret را تغییر نمی‌دهد.</div>
    @endif
    <div class="actions">
        <span class="small">پیش از ادامه، مطمئن شوید این دامنه روی HTTPS است.</span>
        <a class="btn" href="{{ route('installer.database') }}" @if(!$checks['ok']) aria-disabled="true" style="pointer-events:none;opacity:.55" @endif>شروع نصب</a>
    </div>
@endsection
