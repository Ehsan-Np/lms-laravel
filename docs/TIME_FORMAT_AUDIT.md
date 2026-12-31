# ممیزی ساعت ۲۴ساعته و schema زمان

**دامنهٔ قابل بررسی در این workspace:** سورس UI/API، تعریف schema در migrationهای repository و رشته‌های زمان‌ساز فعلی. این گزارش ادعای بازرسی دیتابیس production یا فایل XAMPP کاربر ندارد؛ هیچ اتصال production انجام نشده است. برای دیتابیس نصب‌شده، اجرای inventory امن و read-only روی همان محیط و ثبت engine/version لازم است.

## تصمیم نمایش

- همهٔ ساعت‌های قابل مشاهده/ورودی باید `00:00` تا `23:59` باشند. هیچ label یا picker نباید به AM/PM وابسته باشد.
- نمایش timestamp در UI از `resources/js/time24.ts` و `hourCycle: 'h23'` عبور می‌کند.
- کنترل‌های native `time` و `datetime-local` به‌دلیل نمایش وابسته به locale/browser با ورودی متنی دارای الگوی ۲۴ساعته جایگزین شده‌اند.
- مقدارهای تاریخ-زمان در فرم به قالب ISO-local `YYYY-MM-DDTHH:mm` هستند؛ تاریخ‌ها همچنان Gregorian در ورودی تایپ‌شده‌اند. API validation سمت سرور و timezone/تبدیل UTC در محیط tenant باید جداگانه با آزمون integration پوشش داده شود.
- این قاعده قالب نمایشی است؛ `TIMESTAMP`/`DATETIME`/`TIME` در دیتابیس ذاتاً AM/PM ندارند و مقدارهای موجود را نباید صرفاً برای تغییر نمایش migrate کرد.

## مشاهدهٔ schema در migrations

در baseline migration (`database/migrations/create_lms_schema.php`) ستون‌های نوع `TIME` قابل‌مشاهده عبارت‌اند از:

| جدول | ستون | نوع | قالب معنایی |
|---|---|---|---|
| `timetable_periods` | `starts_at`, `ends_at` | `TIME` | زمان دیواری/روز؛ ذخیره‌سازی بدون AM/PM |
| `transport_stops` | `planned_time` | `TIME NULL` | زمان برنامه‌ریزی‌شده؛ ذخیره‌سازی بدون AM/PM |

رویدادهای واقعی مانند `opens_at`, `closes_at`, `service_at`, `order_closes_at` و زمان‌های audit در ستون‌های timestamp/datetime نگهداری می‌شوند؛ APIهای تقویم timestampهای ISO 8601 تولید می‌کنند. Migrationهای repository پنج فایل‌اند؛ بررسی فقط schema source است، نه نوع ستون و encoding دیتابیس live. رشته‌های آزاد legacy/import، دادهٔ JSON، view/trigger، timezone server و dumpهای بیرونی باید در inventory محیط واقعی نیز جست‌وجو شوند.

## کنترل رگرسیون

`ops/check-24-hour-time-format.mjs` را در CI اجرا کنید. این check باید شکست بخورد اگر UI به `type="time"` / `type="datetime-local"` یا `toLocaleTimeString` بدون قرارداد مشترک برگردد. بعد از تغییرات UI، QA دستی حداقل Chrome/Edge/Firefox روی localeهای ۱۲ساعته و ۲۴ساعته، RTL، screen reader و timezone مصوب مدرسه لازم است.

## کارهای باز برای کل دیتابیس نصب‌شده

1. فقط پس از backup و مجوز DBA، فهرست table/column/type، view/trigger، columnهای متنی با نام/معنای زمان و نمونه‌های ساختگی/ماسک‌شده تهیه شود؛ محتوای واقعی دانش‌آموز در log گزارش نشود.
2. بررسی شود آیا زمان‌ها به صورت متن محلی مانند `3:30 PM` یا `03:30 م` در JSON، تنظیم سفارشی، import batch یا دادهٔ legacy ذخیره شده‌اند. اگر موجود بود، نمونه‌برداری، mapping timezone و تبدیل idempotent با dry-run/rollback لازم است؛ هیچ تبدیل خودکار روی production انجام نمی‌شود.
3. MariaDB نسخهٔ هدف و timezone session/system و PHP/browser round-trip با fixture در CI/staging ایزوله آزموده شوند؛ دادهٔ production به CI منتقل نشود.
