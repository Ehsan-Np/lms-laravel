@extends('installer.layout', ['step' => 3])
@section('title', 'ساخت مدیر و مدرسه | راه‌اندازی مدرسه‌یار')
@section('content')
    <p class="eyebrow">مرحلهٔ سوم از سه</p>
    <h1>مدیر سامانه و مدرسهٔ نخست</h1>
    <p>این حساب دسترسی مدیر سامانه خواهد داشت. شناسهٔ ملی برای ورود استفاده می‌شود؛ آن را با دقت وارد کنید. گذرواژه فقط در همین ارسال به‌صورت هش‌شده ذخیره می‌شود.</p>
    @if(!empty($errors))<div class="errors" role="alert"><ul>@foreach($errors as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    <div class="notice warning">پیش از نصب، یک بار دیگر بررسی کنید که به پایگاه‌دادهٔ خالی و محیط درست وصل هستید. پس از تکمیل، نصب‌کننده قفل می‌شود.</div>
    <form method="post" action="{{ route('installer.complete') }}" autocomplete="off">
        <input type="hidden" name="_install_csrf" value="{{ $csrfToken }}">
        <h2>اطلاعات مدیر</h2>
        <div class="grid">
            <div class="field"><label for="admin_name">نام مدیر</label><input id="admin_name" name="admin_name" value="{{ $values['admin_name'] ?? '' }}" required maxlength="160" autocomplete="name"></div>
            <div class="field"><label for="admin_email">ایمیل</label><input id="admin_email" name="admin_email" type="email" dir="ltr" value="{{ $values['admin_email'] ?? '' }}" required maxlength="190" autocomplete="email"></div>
            <div class="field"><label for="national_id">شناسهٔ ملی مدیر (شناسهٔ ورود)</label><input id="national_id" name="national_id" dir="ltr" inputmode="numeric" value="{{ $values['national_id'] ?? '' }}" required minlength="10" maxlength="10" autocomplete="off"></div>
            <div class="field"><label for="admin_phone">موبایل (اختیاری)</label><input id="admin_phone" name="admin_phone" dir="ltr" inputmode="tel" value="{{ $values['admin_phone'] ?? '' }}" maxlength="24" autocomplete="tel"></div>
            <div class="field"><label for="admin_password">گذرواژه (حداقل ۱۲ نویسه)</label><input id="admin_password" name="admin_password" type="password" minlength="12" maxlength="200" required autocomplete="new-password"></div>
            <div class="field"><label for="admin_password_confirmation">تکرار گذرواژه</label><input id="admin_password_confirmation" name="admin_password_confirmation" type="password" minlength="12" maxlength="200" required autocomplete="new-password"></div>
        </div>
        <h2>اطلاعات مدرسهٔ نخست</h2>
        <div class="grid">
            <div class="field"><label for="organization_name">نام مدرسه</label><input id="organization_name" name="organization_name" value="{{ $values['organization_name'] ?? '' }}" required maxlength="160"></div>
            <div class="field"><label for="organization_slug">شناسهٔ کوتاه لاتین</label><input id="organization_slug" name="organization_slug" dir="ltr" value="{{ $values['organization_slug'] ?? '' }}" placeholder="school-example" required maxlength="120"><span class="help">فقط حروف کوچک انگلیسی، عدد و خط تیره؛ بدون فاصله.</span></div>
        </div>
        <h2>داده‌های نمایشی</h2>
        @if(config('demo.enabled'))
            <label class="check-line"><input type="checkbox" name="import_demo" value="1" @checked(($values['import_demo'] ?? false))> پس از نصب، داده‌های ساختگی دمو را هم درون‌ریزی کن</label>
            <p class="help">این گزینه فقط یک سازمان دمو و حساب‌های ساختگی اضافه می‌کند؛ سازمان و مدیر اصلی تغییر نمی‌کنند. بعداً از تنظیمات مدیر پلتفرم می‌توانید دمو را حذف یا دوباره وارد کنید.</p>
        @else
            <div class="notice">درون‌ریزی دمو اختیاری است. برای فعال‌شدن این انتخاب، میزبان باید پیش از نصب `DEMO_MODE=true` داشته باشد. دمو را می‌توان بعد از نصب نیز از پنل مدیر پلتفرم وارد کرد.</div>
        @endif
        <div class="actions"><a class="back" href="{{ route('installer.database') }}">بازگشت</a><button class="btn" type="submit">نصب مدرسه‌یار</button></div>
    </form>
@endsection
