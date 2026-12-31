# ممیزی کامل‌بودن سورس — ۱۸ دسامبر ۲۰۲۶

## نتیجهٔ اجرایی

در این ممیزی، کد اجرایی backend، routeها، middlewareها، migrationها، رابط React/TypeScript، تست‌ها و اسکریپت‌های عملیات با جست‌وجوی نشانه‌های پیاده‌سازی رهاشده، آزمون‌های contract/inventory و اجرای suite بررسی شدند. **در سورس اجرایی نشانهٔ صریحی مانند `TODO`, `FIXME`, `XXX`, `HACK`, `NotImplemented`, handler خالی یا `debugger`/`console.log` پیدا نشد.** واژهٔ `placeholder` در فرم‌ها عمدتاً متن راهنمای ورودی است، نه placeholder پیاده‌سازی.

این نتیجه به‌معنی اثبات اینکه هر قابلیت محصولیِ قابل‌تصور پیاده شده، یا اینکه همهٔ مسیرها به‌صورت دستی line-by-line بررسی شده‌اند نیست. بک‌لاگ کامل و معیار پذیرش مصوب کل محصول در workspace وجود ندارد و اجرای MariaDB/Redis، provider واقعی و deployment production هم انجام نشده است.

## دامنه و شواهد بررسی

- سورس PHP در `app/`, `bootstrap/`, `config/`, `database/`, `routes/`, `tests/`, `ops/` و `artisan` با lint بررسی شد: **۲۲۱ فایل، بدون خطای syntax**.
- اسکریپت‌های Shell در `ops/` و `docker/` با `bash -n` بررسی شدند: **۱۱ فایل، بدون خطا**.
- inventory جاری routeها: **۱۶۵ API route و ۲۸ controller**. تست‌های inventory تضمین می‌کنند routeها exposure class، middleware boundary و test anchor داشته باشند؛ middleware خصوصی/عمومی، feature-module mapping و permission catalog هم guardهای رگرسیون دارند.
- suite کامل PHPUnit: **۲۴۷ تست و ۳۶۷۲ assertion، موفق** (PHP 8.4.29، PHPUnit 12.5.50، SQLite حافظه‌ای).
- React/TypeScript: `npm run typecheck` موفق؛ `npm run build` موفق. Vite برای chunk اصلی 560.66 kB هشدار advisory بالاتر از 500 kB می‌دهد.
- Playwright: **۵/۵ آزمون E2E موفق**، شامل جریان ثبت‌نام تا تأیید، OTP، گفتگو، تکلیف، آزمون، پرداخت و بررسی WCAG مشخص‌شده در suite.
- جست‌وجوی کد اجرایی برای handler خالی/نشانه‌های debug/پیاده‌سازی ناتمام نتیجه‌ای نداشت.

## نقص‌هایی که ممیزی کشف و در همین مرحله اصلاح کرد

1. **مجوز timetable ناقص در فهرست مجوزها بود.** controller از `timetable.manage` پشتیبانی می‌کرد، اما این کلید در `PermissionCatalog` و برچسب فارسی آن موجود نبود. کلید به catalog افزوده و آزمون مجاز/غیرمجاز در `TimetableApiTest` اضافه شد؛ catalog اکنون ۲۲ مجوز دارد.
2. **مسیرهای media آزمون در نقشهٔ feature و traceability ثبت نشده بودند.** controller فایل سؤال در map ماژول `exams` و inventory امنیتی ثبت شد. لینک‌های media عمداً URL capability امضاشده‌اند تا آزمون مهمان هم بتواند شکل را بار کند؛ اکنون اعتبار امضا، rate limit، feature flag سازمان و تست‌های دسترسی/بازهٔ بایتی به‌صراحت پوشش دارند.
3. **مدیریت timetable از مسیر permission در نمای منتشرشده کامل نبود.** کاربر staff دارای `timetable.manage` در عملیات مدیریت پذیرفته می‌شد، اما `GET /timetable` او را manager حساب نمی‌کرد. مجوز در scope مشاهده هم اعمال شد.
4. **جزئیات attempt آزمون فیلد `organization_id` را eager-load نمی‌کرد.** در پاسخ دارای شکل/media، مقدار tenant برای ساخت URL امضاشده null می‌شد. فیلد به select اضافه شد و آزمون cross-tenant مربوطه اکنون سبز است.
5. **میان‌بُر کنتراست رنگ در فرم دسترسی پایین‌تر از WCAG AA بود.** رنگ `.form-note` اصلاح شد؛ آزمون accessibility و سپس کل پنج آزمون E2E سبز شدند.
6. **برای عملیات مهم timetable و media سؤال تست Feature مشخصی ثبت نشده بود.** تست‌های `TimetableApiTest.php` و `ExamQuestionAssetAccessTest.php` اضافه و در traceability matrix ثبت شدند.
7. **migration baseline روی دیتابیس دارای جدول می‌توانست بدون تشخیص روشن وارد اجرای نامناسب شود.** اکنون baseline پیش از ساخت جدول‌ها هر schema غیرخالی را رد می‌کند؛ تست رگرسیون ثابت می‌کند هیچ جدول LMS ناقصی ساخته نمی‌شود. این guard مسیر ارتقای DB قدیمی را پیاده نمی‌کند؛ upgrade داده‌محور همچنان نیازمند بررسی/برنامه‌ی جداگانه است.

## کیفیت و موارد باز

- `vendor/bin/pint --test` برای **۱۹۷ فایل از ۲۱۹ فایل** اختلاف فرمت گزارش کرد. این‌ها عمدتاً style/whitespace/importهای استفاده‌نشده هستند، نه شکست lint یا نشانهٔ handler خالی. برای جلوگیری از یک تغییر انبوه و پرنویز که خواندن تغییرات منطقی را دشوار کند، بازفرمت سراسری در این مرحله انجام نشد.
- وضعیت فعلی workspace پس از یکپارچه‌سازی و تغییر نام: تنها فایل migration `database/migrations/create_lms_schema.php` است. اشاره‌های شماره‌دار در بخش‌های تاریخی این گزارش نام‌گذاری نسخه‌های قبلی‌اند و نام فایل فعلی نیستند. این فایل در نشست جاری اجرا یا rollback نشده است؛ سازگاری upgrade روی DB قبلی/تولیدی تضمین نمی‌شود و این پروژه هنوز در deployment قبلی منتشر نشده است.
- مهاجرت/upgrade/rollback روی MariaDB واقعی، Redis چند-worker، حجم بالا و هم‌زمانی production تأیید نشده‌اند.
- adapterهای پیامک/ربات/پرداخت در sandbox یا حساب واقعی provider آزمایش نشده‌اند.
- این suite همهٔ ترکیب‌های endpoint × role × tenant × permission را اثبات نمی‌کند؛ test anchor و inventory، traceability و regression ارزشمندند اما جای بازبینی امنیتی مستقل را نمی‌گیرند.
- مواردی مانند realtime/WebSocket، proctoring، question bank/rubric و استعلام بیرونی هویت/مدرک در مستندات به‌عنوان امکانات پیاده‌نشده/خارج از دامنهٔ فعلی ذکر شده‌اند؛ نبودشان به‌خودی‌خود نشانهٔ کد رهاشده نیست، اما اگر جزو معیار پذیرش محصول باشند، باید به backlog رسمی افزوده و جداگانه پیاده شوند.

## فایل‌های مرجع

- `IMPLEMENTATION_AUDIT.md` — وضعیت قابلیت‌ها، محدودیت‌های محیطی و سابقهٔ اصلاحات.
- `PROGRESS_STATUS.md` — نتایج اعتبارسنجی جاری و مرز اطمینان.
- `PERMISSION_TEST_MATRIX.md` — نگاشت مجوز به تست‌های هدفمند.
- `IMPLEMENTATION_PLAN.md` — کارهای امنیت/استقرار باقیمانده.
