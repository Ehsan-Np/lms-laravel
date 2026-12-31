@extends('installer.layout', ['step' => 3])
@section('title', 'نصب کامل شد | مدرسه‌یار')
@section('content')
    <div class="complete" aria-hidden="true">✓</div>
    <p class="eyebrow">راه‌اندازی با موفقیت انجام شد</p>
    <h1>مدرسه‌یار آمادهٔ شروع است</h1>
    <p>مدیر سامانه و مدرسهٔ «{{ $organizationName }}» ساخته شدند. نصب‌کننده قفل شد و دیگر از وب قابل اجرا نیست.</p>
    <div class="notice"><strong>حساب مدیر:</strong> {{ $adminEmail }}<br>برای ورود، شناسهٔ ملی واردشده در مرحلهٔ قبل و گذرواژهٔ تعیین‌شده را استفاده کنید.</div>
    @if($demoImportRequested && $demoImported)
        <div class="notice"><strong>دمو درون‌ریزی شد.</strong> سازمان و داده‌های ساختگی اضافه شدند؛ در تنظیمات مدیر پلتفرم می‌توانید حساب‌های نمایشی، شخصی‌سازی یا حذف دمو را مدیریت کنید.</div>
    @elseif($demoImportRequested)
        <div class="notice warning"><strong>نصب اصلی موفق بود ولی درون‌ریزی دمو انجام نشد.</strong> دیتابیس یا نصب اصلی پاک نشده است. پس از ورود، تنظیمات مدیر پلتفرم را بررسی کنید یا ابتدا DEMO_MODE را در میزبان فعال کنید.</div>
    @else
        <div class="notice">دمو وارد نشده است. هر زمان خواستید می‌توانید پس از فعال‌سازی DEMO_MODE، آن را از تنظیمات مدیر پلتفرم درون‌ریزی کنید.</div>
    @endif
    <div class="notice warning"><strong>پس از نصب:</strong> از پوشهٔ پروژه یک backup امن بگیرید، HTTPS و ایمیل/پیامک/درگاه‌ها را تنظیم کنید و برای کارهای صف، worker و scheduler را طبق راهنمای استقرار فعال کنید.</div>
    <div class="actions"><span class="small">اطلاعات ورود در این صفحه نمایش داده نمی‌شود.</span><a class="btn" href="{{ route('dashboard') }}">رفتن به برنامه</a></div>
@endsection
