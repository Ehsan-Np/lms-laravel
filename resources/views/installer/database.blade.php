@extends('installer.layout', ['step' => 2])
@section('title', 'اتصال پایگاه‌داده | راه‌اندازی مدرسه‌یار')
@section('content')
    <p class="eyebrow">مرحلهٔ دوم از سه</p>
    <h1>اتصال پایگاه‌داده</h1>
    <p>یک پایگاه‌دادهٔ خالی و کاربر محدود به همان پایگاه‌داده آماده کنید. گذرواژه فقط برای آزمون اتصال و ذخیرهٔ تنظیم امن استفاده می‌شود؛ در صفحه یا session نمایش داده نمی‌شود.</p>
    @if(!empty($errors))<div class="errors" role="alert"><ul>@foreach($errors as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif

    @if($environmentManaged)
        <div class="notice"><strong>تنظیمات از محیط سرور می‌آیند.</strong><br>مقادیر اتصال در secretها یا تنظیمات سرویس قرار دارند؛ آن‌ها در مرورگر دریافت یا تغییر داده نمی‌شوند. پورتِ خوانده‌شده/پیشنهادی پایگاه‌داده: <b dir="ltr">{{ $portInfo['port'] ?? 3306 }}</b> — {{ $portInfo['message'] ?? 'از تنظیمات محیط سرور خوانده شده است.' }} ادامه فقط اتصال را آزمایش می‌کند و خالی‌بودن DB را می‌سنجد.</div>
        <form method="post" action="{{ route('installer.database.save') }}">
            <input type="hidden" name="_install_csrf" value="{{ $csrfToken }}">
            <div class="actions"><a class="back" href="{{ route('installer.welcome') }}">بازگشت</a><button class="btn" type="submit">آزمایش اتصال و ادامه</button></div>
        </form>
    @else
        <form method="post" action="{{ route('installer.database.save') }}" autocomplete="off">
            <input type="hidden" name="_install_csrf" value="{{ $csrfToken }}">
            <div class="grid">
                <div class="field full"><label for="driver">نوع پایگاه‌داده</label>
                    <select id="driver" name="driver" required>
                        <option value="mysql" @selected($driver === 'mysql')>MySQL</option>
                        <option value="mariadb" @selected($driver === 'mariadb')>MariaDB</option>
                        @if(app()->environment(['local','testing']))<option value="sqlite" @selected($driver === 'sqlite')>SQLite (فقط توسعه/آزمون)</option>@endif
                    </select>
                    <span class="help">برای production از MySQL یا MariaDB استفاده کنید؛ SQLite فقط در حالت local/testing نمایش داده می‌شود.</span>
                </div>
                <div class="field db-field"><label for="host">میزبان</label><input id="host" name="host" value="{{ $values['host'] ?? '127.0.0.1' }}" autocomplete="off" required></div>
                <div class="field db-field"><label for="port">پورت MySQL/MariaDB</label><input id="port" name="port" type="number" min="1" max="65535" step="1" value="{{ $values['port'] ?? ($portInfo['port'] ?? 3306) }}" inputmode="numeric" aria-describedby="port-help" required><span class="help" id="port-help">{{ $portInfo['message'] ?? 'اگر پنل هاست پورت دیگری اعلام کرده، همان مقدار را وارد کنید.' }}</span></div>
                <div class="field db-field"><label for="database">نام پایگاه‌داده</label><input id="database" name="database" value="{{ $values['database'] ?? '' }}" autocomplete="off" required></div>
                <div class="field db-field"><label for="username">نام کاربری پایگاه‌داده</label><input id="username" name="username" value="{{ $values['username'] ?? '' }}" autocomplete="username" required></div>
                <div class="field db-field full"><label for="password">گذرواژهٔ پایگاه‌داده</label><input id="password" name="password" type="password" autocomplete="new-password"><span class="help">پس از ارسال، برای امنیت دوباره در فرم نمایش داده نمی‌شود.</span></div>
                @if(app()->environment(['local','testing']))
                    <div class="field full sqlite-field" hidden><label for="sqlite_path">مسیر فایل SQLite</label><input id="sqlite_path" name="sqlite_path" value="{{ $values['sqlite_path'] ?? database_path('installer.sqlite') }}"><span class="help">فایل باید در مسیر قابل‌نوشتن و خارج از web root باشد.</span></div>
                @endif
                <div class="field full"><label for="app_url">نشانی اصلی برنامه</label><input id="app_url" name="app_url" dir="ltr" value="{{ $values['app_url'] ?? $appUrl ?? config('app.url') }}" required><span class="help">در production از نشانی HTTPS واقعی سایت استفاده کنید.</span></div>
            </div>
            <div class="actions"><a class="back" href="{{ route('installer.welcome') }}">بازگشت</a><button class="btn" type="submit">بررسی پایگاه‌داده</button></div>
        </form>
        @if(app()->environment(['local','testing']))
        <script>
            (() => {
                const driver = document.getElementById('driver');
                const mysqlFields = document.querySelectorAll('.db-field');
                const sqliteField = document.querySelector('.sqlite-field');
                const refresh = () => {
                    const sqlite = driver.value === 'sqlite';
                    mysqlFields.forEach((field) => field.hidden = sqlite);
                    if (sqliteField) sqliteField.hidden = !sqlite;
                    ['host','port','database','username'].forEach((name) => {
                        const field = document.querySelector(`[name="${name}"]`);
                        if (field) field.required = !sqlite;
                    });
                    const sqlitePath = document.getElementById('sqlite_path');
                    if (sqlitePath) sqlitePath.required = sqlite;
                };
                driver.addEventListener('change', refresh); refresh();
            })();
        </script>
        @endif
    @endif
@endsection
