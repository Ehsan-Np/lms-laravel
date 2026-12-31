# تحویل و کنترل کیفیت گزارش‌ها، فونت‌ها و پروژه

> **وضعیت ممیزی تکمیلی ۱۸ دسامبر ۲۰۲۶:** برای وضعیت کامل‌بودن و مرزهای پذیرش، `docs/PROJECT_COMPLETENESS_AUDIT_2026-12-18.md` مرجع جاری این checkpoint است. در اجرای تازه، Playwright **۱۰/۱۰**، PHP lint **۳۳۴ فایل**، `npm run check:time-format` (**۲۵۰ فایل/۳ locale**) و `npm run typecheck` موفق شدند. آخرین اجرای مستقیم PHPUnit ثبت‌شده **۳۵۰ تست / ۵٬۹۲۳ assertion OK** روی SQLite است؛ MariaDB/Redis/provider/production هنوز اثبات نشده‌اند. بخش‌های زمانی پایین‌تر این سند شامل snapshotهای تاریخی با نتایج قدیمی‌تر هستند و نباید بر این یادداشت جاری غلبه کنند.

## تغییرهای جدید و QA همین نوبت (۱۸ دسامبر ۲۰۲۶)

- ساعت رابط یکپارچه شد: نمایش timestamp/time از `resources/js/time24.ts` و `hourCycle: h23` عبور می‌کند؛ کنترل‌های locale-dependent `time` و `datetime-local` به متنِ ۲۴ساعته تبدیل شدند؛ middleware API ورودی‌های دارای marker ساعت ۱۲ساعته را رد می‌کند. `ops/check-24-hour-time-format.mjs` در CI سه locale (`en-US`, `fa-IR`, `de-DE`) و source UI/API/schema را بررسی می‌کند. تازه در این نوبت: `npm run check:time-format`, `npm run typecheck` و `npm run build` موفق. این بررسی هنوز XAMPP/مرورگر کاربر و دیتابیس نصب‌شده را نخوانده است.
- در migrationهای repository، دو ستون `TIME` در `timetable_periods` و یک ستون `TIME NULL` در `transport_stops` دیده شد؛ این نوع‌ها به خودی خود meridiem ذخیره نمی‌کنند. live DB، JSON آزاد، legacy dump یا دادهٔ XAMPP بررسی نشد؛ هیچ تغییر داده‌ای/مهاجرت زمانی اجرا نشده است. جزئیات `docs/TIME_FORMAT_AUDIT.md`.
- baseline محصول و sign-off workbook در `docs/PRODUCT_BASELINE.md` ایجاد شد؛ وضعیت آن عمداً **DRAFT / منتظر تصویب مدرسه** است. سه MVP جریان پیشنهادی‌اند، نه تصمیم مصوب. ماتریس تولیدی `docs/access-handler-matrix.csv` ۲۹۷ route را inventory می‌کند؛ ستون authorization و test-caseها عمداً `PENDING_HANDLER_REVIEW` هستند و هنوز به معنی review تک‌تک handlerها نیستند.
- حذف پروندهٔ انضباطی و پیگیری غیبت تا تعیین تکلیف cascade/نگهداری history با gate سرور `MANUAL_CASE_ERASURE_ENABLED=false` خاموش است. تست ۳ مسیر no-mutation اضافه شد، اما PHPUnit بعد از تغییرهای PHP این نوبت اجرا نشد؛ PHP CLI در این workspace در دسترس نبود. profile حساس سلامت/بیمه/حمایت همچنان خودکار پاک نمی‌شود و مسیر آن دستی/نقش‌مجاز باقی است.
- package builder metadata ZIP را deterministic می‌کند و runtime requirementهای PHP/Sodium/DB را به manifest می‌افزاید؛ CI اکنون دو build پی‌درپی را با hash یکسان می‌سنجد. این CI اجرا نشده؛ ZIP قبلی `/home/user/madreseyar-v1.0.0.zip` برای این تغییرها بازسازی نشده است. XAMPP web probe در `ops/xampp-web-runtime-probe.php` فقط پس از کپی دستی به public و درخواست loopback قابل اجراست و اینجا از دستگاه کاربر اجرا نشده است.
- برای اجرای این checkpoint، PHP/Composer CLI و Git metadata در workspace فعلی نبود؛ بنابراین PHP lint، PHPUnit تازه، بسته‌سازی/manifest smoke، CI، MariaDB/Redis و probe محیط واقعی انجام نشدند. نتایج PHP قبلی در بخش تاریخی زیر را نباید به‌عنوان اجرای جدید این checkpoint گزارش کرد.


## آخرین اجرای کامل workspace و دامنهٔ شواهد

آزمون‌های کامل در این مرحله تازه اجرا شده‌اند. همهٔ داده‌ها ساختگی/ایزوله‌اند؛ هیچ production DB، secret یا XAMPP کاربر در این بررسی استفاده نشده است.

- PHPUnit `--no-coverage`: **۳۴۲ تست / ۵٬۸۲۹ assertion، موفق** روی PHP 8.4.29 و SQLite؛ آزمون‌های حذف دستی حساس شامل این شمارش‌اند.
- Playwright Chromium: **۹/۹ موفق**. یک اجرای هم‌زمان قبلی یک timeout انتظار UI داشت؛ همان سناریو جداگانه و سپس suite کامل به‌صورت سری موفق اجرا شد.
- `npm run typecheck` و `npm run build`: موفق؛ Pint روی ۸ فایل PHP تغییریافته و PHP lint روی ۸ فایل موفق.
- آزمون‌های targeted `SensitiveManualDeletionTest`, `SensitiveRetentionPolicyTest` و `RetentionPolicyApiTest`: **۷ تست / ۸۰ assertion، موفق**.
- `composer validate --no-check-publish` و `composer check-platform-reqs --no-dev`: snapshot قبلی موفق روی PHP workspace با Sodium فعال؛ این دو فرمان در همین بازآزمایی تکرار نشدند.
- بستهٔ تازه با نام محصول `madreseyar-v1.0.0` در `/home/user/madreseyar-v1.0.0.zip` ساخته شد: **۹٬۷۳۷ فایل checksummed، ۲۵٬۳۷۸٬۴۲۷ بایت**؛ SHA-256: `55622ed3157043b8ca3c226a1a6cf216fc820f3f5dbc11b060b1519051f3509c`. اعتبارسنجی manifest و hash همهٔ فایل‌ها موفق بود؛ `.env`/`APP_KEY` در بسته وجود نداشت. با MySQL عمداً غیرقابل‌دسترس، `/` به `/install` redirect شد و `/install` و `faces.css` هر دو HTTP 200 دادند. Composer در workspace نبود؛ بسته‌ساز از vendor کامل موجود استفاده کرد و warning ثبت کرد، پس vendor production-only با Composer در CI تولید نشده است. Installer همچنان Sodium را اجباری می‌سنجد. قالب نسخهٔ نمایشی/بسته حالا همان `madreseyar-v1.0.0` مورد درخواست کاربر است؛ این label به‌تنهایی تأیید production نیست.
- فونت bundled Arad در هر مرحلهٔ wizard و SPA موجود است؛ E2E فونت CSS و assetهای فونت را بررسی کرده است. فایل‌های فونت محلی‌اند و مسیرهای relative برای نصب زیردایرکتوری استفاده می‌شوند.

### ممیزی retention و حذف دستی دادهٔ حساس — ۱۸ دسامبر ۲۰۲۶

- فرمان واقعی `privacy:retention --execute --confirm=PRIVACY-RETENTION-EXECUTION` با سیاست retention عادیِ تأییدشده اجرا شد؛ پروندهٔ انضباطی، پروفایل دانش‌آموز، مدارک insurance/support و پیام‌های گفتگوی متصل به دانش‌آموز باقی ماندند. نوع‌های `other` نیز از retention فایل خانواده خارج‌اند. proposal/approval و dry-run حساس همچنان `purge_enabled=false` دارند و خودکار حذف نمی‌کنند.
- اکنون حذف صریح فقط در مسیر دستی افزوده شده: پاک‌کردن فیلدهای سلامت/بیمه/حمایت دانش‌آموز، حذف پروندهٔ انضباطی و حذف پروندهٔ پیگیری غیبت. همهٔ این مسیرها مدیر مدرسه/سازمان یا مدیر سامانه، دلیل اجباری، عبارت تأیید `DELETE`، tenant-scope و audit می‌خواهند؛ نقش staff و رکورد tenant دیگر رد می‌شوند.
- حذف مورد پروندهٔ انضباطی، اعتراض‌های متصل را به‌واسطهٔ FK cascade نیز حذف می‌کند؛ حذف پروندهٔ پیگیری، action history آن را cascade می‌کند. تعداد وابستگی‌های حذف‌شده در پاسخ/audit کمینه ثبت می‌شود. Legal hold فعال، حذف دستی پرونده را با `409` متوقف می‌کند. پروفایل حساس فقط سه فیلد رمزگذاری‌شده را خالی می‌کند و خود دانش‌آموز/ثبت‌نام حذف نمی‌شود.
- درخواست ایجاد hold برای رکورد tenant دیگر `404` شد؛ دسترسی staff به تنظیمات/حذف حساس `403` شد؛ دلیل hold با ciphertext در DB و متن رمزگشایی‌شده در پاسخ کنترل شد؛ hold فعال پرونده را از شمارش dry-run خارج کرد.
- `routes/console.php` فاقد schedule برای `privacy:retention` یا `attachments:prune-orphans --force` است. اجرای هدفمند: PHP 8.4.29، SQLite محلی؛ **۷ تست / ۸۰ assertion** موفق. Full PHPUnit **۳۴۲/۵٬۸۲۹** و Playwright **۹/۹** نیز موفق‌اند. این‌ها محیط workspace را پوشش می‌دهند، نه MariaDB/XAMPP/production.

### Gateهای محیطیِ هنوز باز

- **XAMPP/Apache کاربر تأیید نشده است.** لاگ قبلی صریحاً خطای load برای `sodium`/`php_sodium.dll` داشت؛ علت قطعی باید از خروجی probe وب شامل `PHP_VERSION`, `php_ini_loaded_file()`, `php_ini_scanned_files()`, `extension_dir` و `extension_loaded('sodium')` تأیید شود. `docs/SODIUM_FONT_AUDIT_2026-12-27.md` روش تشخیص دارد.
- GitHub Actions روی commit جاری، MariaDB دقیق `11.4` و Redis `7-alpine` در این workspace اجرا/تأیید نشده‌اند.
- Wizard و backup/restore در Docker/production-like host، `ops/restore-drill.sh` با age و artifact رمزگذاری‌شده، providerهای واقعی/SMS/پرداخت، upgrade از هر schema موجود، performance/load و restore production-like هنوز gateهای مجزای بازند.
- هیچ install، migration، restore یا deploy روی production انجام نشده است. Wizard فقط DB خالی را می‌پذیرد؛ پشتیبانی عمومی upgrade از هر نسخه/schema ادعا نمی‌شود.


### وضعیت قبلی ثبت‌شده

## نتیجهٔ بازبینی اجراشده

در این workspace یک PHP CLI محلی 8.4.29 با PDO SQLite در دسترس قرار گرفت و آزمون‌ها فقط روی SQLite حافظه‌ای و پایگاه‌دادهٔ اختصاصی E2E اجرا شدند. هیچ credential یا اتصال دیتابیس production استفاده نشد.

- `vendor/bin/phpunit --no-coverage`: **۲۸۷ تست، ۵٬۲۵۱ assertion؛ همه موفق**.
- `npm run test:e2e`: **۹ سناریوی مرورگر؛ همه موفق**. E2E از `tests/e2e/runtime.sqlite` استفاده می‌کند و global setup همان فایل آزمایشی را از نو می‌سازد.
- PHP lint روی فایل‌های PHP برنامه، bootstrap، config، migrationها، routeها، testها و ops: موفق.
- Laravel Pint روی ۱۶ فایل تغییریافته: بدون ایراد قالب‌بندی.
- `npm run typecheck` و `npm run build`: موفق.
- `php artisan migrate:fresh` با `DB_CONNECTION=sqlite` و `DB_DATABASE=:memory:`: baseline و migration فونت هر دو با موفقیت اجرا شدند.
- بررسی‌های قبلی shell syntax و YAML پیکربندی‌های Compose نیز موفق بوده‌اند.

بازبینی آزمون‌ها چند مشکل واقعی را آشکار کرد و اصلاح شد: آرگومان‌های `groupBy` در گزارش غیبت، style پیش‌فرض XLSX از شیء نادرست خوانده می‌شد، eager-load دانش‌آموز در گزارش نمره نوع callback نادرست داشت، پاسخ ایجاد سیاست نمره HTTP status نادرست داشت، چند مورد پوشش/دسته‌بندی route و fixtureهای retention/migration منسوخ بودند، و چند locator در E2E با رابط واقعی هم‌خوان نبودند. پس از اصلاح‌ها، PHPUnit و کل E2E دوباره سبز شدند.

## محدودیت‌هایی که هنوز باید صریح بمانند

- اجرای بالا صحت یک **نصب تمیز SQLite** و suiteهای فعلی را ثابت می‌کند؛ جایگزین تمرین upgrade از نسخهٔ واقعاً نصب‌شده روی دیتابیس و داده‌های staging نیست.
- روی دیتابیس واقعی یا production هیچ migration، install، restore یا deploy اجرا نشده است. عملیات production عمداً انجام نشده‌اند.
- Docker image و Compose test، MariaDB/MySQL، Redis، backup/restore روی storage واقعی، rollback/deploy shared-host و integration واقعی SMS/پرداخت در این workspace end-to-end اجرا نشده‌اند. providerهای E2E محلی/mock هستند.
- Build Vite چند هشدار می‌دهد که URLهای مطلق `/fonts/builtin/*.woff2` هنگام build resolve نشده‌اند و برای resolve در runtime نگه داشته شده‌اند. فایل‌های فونت در `public/fonts/builtin` موجودند، اما درخواست شبکهٔ هر فونت و رندر بصری همهٔ خانواده‌ها به‌طور مجزا در مرورگر آزموده نشده است.
- فونت‌های upstream مجوزهای جدا دارند؛ پیش از توزیع تجاری فهرست `docs/FONT_BUNDLE_LICENSES.md` را بررسی و مجوز هر فونت را تأیید کنید.
- XLSX نام فونت را در style ذخیره می‌کند اما فونت را در فایل embed نمی‌کند؛ نتیجه به فونت نصب‌شده در دستگاه گیرنده وابسته است.

## اجرای مجدد QA

نیازمندی‌های معمول محیط توسعه: PHP 8.4 با extensionهای موردنیاز `Dockerfile`، Composer 2، Node 20 یا 22 و npm. سپس:

```bash
composer install
npm ci
npm run typecheck
npm run build
vendor/bin/phpunit --no-coverage
npm run test:e2e
```

برای PHPUnit با Docker و SQLite در حافظه:

```bash
docker compose -f docker-compose.test.yml run --build --rm php-tests
```

پیکربندی Playwright در `playwright.config.ts` از `tmpdir()` و DB اختصاصی `schoolyar-playwright-e2e.sqlite` استفاده می‌کند؛ `tests/e2e/global-setup.ts` آن را پاک‌سازی/بازسازی و seed می‌کند و teardown نیز فایل DB/WAL/SHM را حذف می‌کند. این مسیر را به هیچ DB حاوی دادهٔ واقعی تغییر ندهید.

## نصب تازه و ارتقای نصب موجود

نصب‌کنندهٔ مرورگری `/install` برای نصب تازهٔ سه‌مرحله‌ای اضافه شده است؛ شرح پیش‌نیاز، مسیر Docker/Shared hosting و محدودیت‌های امنیتی در `docs/INSTALLER.md` است. نصب‌کننده فقط DB خالی را می‌پذیرد و هیچ‌گاه داده یا جدول موجود را حذف نمی‌کند. برای راه‌اندازی دستی/CI، `php artisan migrate --force` همچنان در دسترس است.

Migrationهای فعلی شامل baseline `create_lms_schema.php`، جدول ثبت وضعیت نصب و migration افزایشی فونت هستند. baseline روی DB خالی نصب می‌کند یا فقط lineage مشخص قدیمی Schoolyar موجود در `tests/Fixtures/LegacyMigrations` را ارتقا می‌دهد؛ این پشتیبانی عمومی برای هر نسخه/هر schema نیست. Migrationهای تاریخی‌ای که در auditها آمده‌اند در این پوشهٔ فعلی وجود ندارند. پیش از ادعای پشتیبانی upgrade از یک ریلیز دیگر، نسخهٔ مبدأ، جدول `migrations` و schema واقعی آن را روی clone امن تطبیق دهید؛ هیچ baseline را برای دور زدن این محدودیت روی DB موجود اجرا نکنید.

Backlog معیارهای پذیرش و release gateها: `docs/REQUIREMENTS_TRACEABILITY.md`.

### نصب تازه

1. روی میزبان/کانتینر مقصد نسخهٔ PHP، extensionها، Node و سرویس‌های مطابق README و Dockerfile را بررسی کنید.
2. پایگاه‌دادهٔ خالی و کاربر اختصاصی آماده کنید؛ در مسیر مرورگری `/install` را باز و پیش‌نیازها و اتصال DB را تأیید کنید. در Docker Compose، ابتدا secretها و سرویس‌ها را طبق `docs/INSTALLER.md` آماده کنید.
3. wizard migrationها را اعمال و مدیر سامانه/مدرسهٔ نخست را می‌سازد. سپس `php artisan migrate:status`، readiness، ورود، assetها، فونت محلی، گزارش‌ها و خروجی XLSX را در staging بررسی کنید.

### ارتقای نصب موجود

1. backup رمزگذاری‌شده و آزمون restore قابل‌بازیابی در staging انجام دهید.
2. migrationهای ثبت‌شده و schema همان نسخه را بررسی کنید. baseline `create_lms_schema.php` برای DB ناشناخته یا ارتقای عمومی نیست.
3. فقط روی clone از lineage دقیقاً پشتیبانی‌شده و با همان DB engine، `migrate:status` و migrationهای pending را آزمایش کنید؛ migration فونت و جدول ثبت install افزایشی‌اند.
4. آزمون‌های smoke، صف/cron، گزارش‌ها، فایل‌های خصوصی و روش rollback عملیاتی را انجام دهید.
5. اجرای واقعی production به backup بازیابی‌پذیر، staging موفق و تأیید DBA/مالک نیاز دارد. `migrate:fresh`، rollback کورکورانه یا restore روی production در این QA مجاز نیست.

برای تمرین restore و deploy از دستورالعمل‌های `ops/` و `docs/REPORT_EXPORTS_AND_FONTS.md` استفاده کنید؛ اجرای موفق آن‌ها در محیط واقعی همچنان به staging و مقادیر واقعیِ تأییدشدهٔ اپراتور نیاز دارد.
