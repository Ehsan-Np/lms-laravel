# گزارش اجرای پیگیری درخواست تکمیل سامانه

**نسخهٔ محصول:** `madreseyar-v1.0.0` (نام‌گذاری، نه تأیید production)  
**وضعیت کلی:** بخش‌های زیر پیاده‌سازی و بررسی ایستا شده‌اند؛ کاربرگ baseline و ماتریس endpoint هنوز sign-off/handler review نشده و پروژه برای production پذیرفته نشده است. برای ممیزی جامع‌تر و وضعیت دقیق «باز/تأییدنشده»، `docs/PROJECT_COMPLETENESS_AUDIT_2026-12-18.md` مرجع همین checkpoint است.

## پیاده‌سازی‌های انجام‌شده

1. **ساعت ۲۴ساعته در UI/API:** formatter مشترک `resources/js/time24.ts` با `hourCycle: h23` برای Calendar، audit، گزارش چاپی، یادآوری، assignment/course، اعلان، grade report، retention، nutrition و مسیرهای مرتبط استفاده می‌شود. کنترل‌های native وابسته به locale `time`/`datetime-local` جایگزین input متنیِ صریح ۲۴ساعته شدند. API middleware `RejectTwelveHourClockInput` timestamp/time inputs دارای marker ساعت ۱۲ساعته را با 422 رد می‌کند. آزمون static `ops/check-24-hour-time-format.mjs` sourceهای برنامه، Laravel API، viewها و migrationها را برای الگوهای رگرسیون می‌گردد و سه locale را می‌آزماید.
2. **مرور schema زمان:** `docs/TIME_FORMAT_AUDIT.md` نوع‌های زمان موجود در migrationها را ثبت می‌کند: `timetable_periods.starts_at/ends_at` و `transport_stops.planned_time` از نوع SQL `TIME` هستند؛ timestampها به‌صورت ISO/SQL نگهداری می‌شوند. برای تغییر نمایش، data migration لازم نیست و انجام نشد.
3. **baseline و MVP:** `docs/PRODUCT_BASELINE.md` اکنون نقش‌های مشاهده‌شده، منطقهٔ زمانی/locale پیش‌فرض، حوزه‌های تصمیم‌گیری و معیارهای پذیرش سه workflow پیشنهادی را به صورت فرم sign-off دارد. وضعیت عمداً `DRAFT / منتظر تصویب مدرسه` است؛ هیچ قانون آموزشی، تقویم یا سیاست مالی جدید فرض نشده.
4. **route handler inventory:** `tools/generate_access_matrix.py` از `routes/api.php` تعداد **۳۰۱ route** را ثبت می‌کند. `docs/access-handler-matrix.csv` ستون‌های نقش/permission/ownership/tenant/state/deny-test را برای تکمیل دارد؛ مقادیر امنیتی ۳۰۱ ردیف هنوز `PENDING_HANDLER_REVIEW`، مرجع تست `PENDING` و وضعیت `NOT_REVIEWED` هستند. این inventory به معنی بازبینی کامل routeها نیست.
5. **reversible roster backend:** migration جدول‌های batch/item، service انتقال/ثبت‌نام/حذف در transaction، audit، preview بدون mutation، apply با تأیید صریح، rollback مشروط به عدم تغییر بعدی، فهرست paginated tenant-scoped و API client اضافه شد. حذف سازمان به‌دلیل وجود تاریخچهٔ batch محدود می‌شود؛ هنوز UI کلاس‌ها به preview/تأیید/rollback متصل نشده و مسیر CRUD قدیمی کلاس‌ها جداگانه نیازمند هم‌راستاسازی است.
6. **cascade deletion gate:** cascade موجود در دو مسیر پروندهٔ انضباطی و پیگیری غیبت تا تعیین تکلیف مدرسه خاموش شد. config جدید `privacy.manual_case_erasure_enabled` و default `MANUAL_CASE_ERASURE_ENABLED=false` درخواست حذف را پیش از mutation با 409 متوقف می‌کند. تست no-mutation برای پرونده، appeal و action history افزوده شد. حذف خودکار profile سلامت/بیمه/حمایت فعال نشده و مسیر دستی قبلی مجازمانده است.
7. **package/recovery:** ZIP builder، entryها را مرتب و timestamp را deterministic می‌کند؛ `schoolyar-release.json` requirements PHP (`>=8.4.1`)، extensionهای لازم از جمله Sodium، و حداقل DB را اعلام می‌کند. دو build/hash یکسان در CI افزوده شد. `docs/RELEASE_BUILD_AND_RECOVERY.md` مسیر build، CI، نصب، upgrade، backup/restore و rollback را ثبت می‌کند.
8. **XAMPP web SAPI:** `ops/xampp-web-runtime-probe.php` یک probe کم‌خطر loopback-only برای PHP/Sodium وب است؛ روش کپی یک‌باره و حذف فوری در runbook آمده است.

## شواهد آزمون همین تغییرها

- اعتبارسنجی تازهٔ این مرور: `npm run check:time-format` — **۲۵۰ فایل source / ۳ locale**؛ `npm run typecheck`؛ `npm run test:e2e` — **۱۰/۱۰**؛ PHP lint — **۳۳۴ فایل**؛ `bash -n` — **۱۳ فایل**؛ `python3 tools/generate_access_matrix.py` — **۳۰۱ route**.
- محیط تست کاربرمحور ساخته شد: PHP **8.4.29** و Composer **2.11.4** در `~/.local/opt/schoolyar-test-runtime` و wrapperهای `~/.local/bin`؛ SHA-256 پیش از نصب بررسی می‌شود؛ SQLite موقت برای تست‌ها انتخاب شد تا daemon/credential/هزینهٔ MariaDB برای suite پایه لازم نباشد. راه‌اندازی در `ops/setup-local-test-runtime.sh` و دستورها در `docs/LOCAL_TEST_RUNTIME.md` است.
- اعتبارسنجی checkpoint قبلی موفق: `composer validate --strict`، `composer check-platform-reqs`، پنج migration روی SQLite، PHP lint **۳۲۷ فایل**، `vendor/bin/phpunit --no-progress` — **۳۴۶ تست / ۵۸۴۳ assertion**، `npm run test:e2e` — **۱۰/۱۰**، `npm run typecheck` و `npm run build`.
- اعتبارسنجی همین تغییر roster: PHP lint فایل‌های roster/controller/routes/config/migration/test موفق؛ `vendor/bin/phpunit --no-progress tests/Feature/ReversibleRosterChangeTest.php tests/Feature/FeatureModuleEnforcementTest.php` — **۹ تست / ۶۳ assertion موفق**؛ کل `vendor/bin/phpunit --no-progress` — **۳۵۰ تست / ۵۹۲۳ assertion OK**؛ `npm run typecheck` و `npm run build` موفق. تست‌ها روی SQLite اجرا شدند؛ MariaDB واقعی تأیید نشده.
- هنوز اجرا نشده: MariaDB و Redis service-backed integration، Laravel release/package smoke، تکرارپذیری ZIP، CI واقعی، XAMPP web probe و آزمون واقعی/دستگاهی iOS/Android. SQLite test pass معادل تأیید dialect/locking MariaDB یا production نیست. نتیجه‌های قبلی QA در `docs/QA_HANDOFF.md` checkpoint تاریخی‌اند و اجرای تازه محسوب نمی‌شوند.
- ZIP قبلی `/home/user/madreseyar-v1.0.0.zip` پیش از این تغییرات ساخته شده و آخرین docs/manifest را تضمین نمی‌کند؛ برای artifact نهایی باید در CI با Composer و `SOURCE_DATE_EPOCH` بازسازی شود.

## مواردی که هنوز اجرا نشده‌اند یا به تصویب وابسته‌اند

- **تصویب baseline:** نقش‌های نهایی، campus/مقطع/پایه/رشته، سال و تقویم، locale/timezone، operation policy و evidence/owner/acceptance هر کدام.
- **انتخاب و پذیرش سه workflow MVP** و خارج از دامنه؛ هیچ‌کدام در این checkpoint end-to-end پذیرفته نشده‌اند.
- **ممیزی تک‌تک handlerها/۳۰۱ route:** ماتریس صرفاً inventory است؛ برای هر ۳۰۱ ردیف role/permission/ownership/tenant/state/test reference هنوز review ثبت نشده و denial no-mutation/no-leak کامل نیست.
- **تصمیم cascade:** مدرسه باید cascade vs archive/anonymize را همراه retention/audit/appeal obligations تصویب کند؛ تا آن زمان config باید false بماند.
- **UI roster:** backend preview/apply/rollback/history آماده و تست شده، اما صفحهٔ کلاس هنوز preview و تأیید صریح را اجرا نمی‌کند و CRUD فعلی کلاس مسیر roster جداگانه دارد؛ قبل از پذیرش باید این دو مسیر یکپارچه و UI برای تاریخچه/rollback اضافه شود.
- **آغاز سال تحصیلی، rollback import roster، ارتقای گروهی/transfers end-to-end، portal کامل خانواده، import/export عمومی CSV/XLSX، rubric/versioned grade workflow، delivery receipts/retry/consent، financial event ledger/refund/dual approval، mobile/accessibility acceptance** هنوز توسعه/پذیرش کامل ندارند.
- P2های بانک سؤال، barcode/reservation library، transport check-in، تغذیه با دادهٔ مالک‌دار، multi-campus، SSO/LTI/SCORM و partner API هنوز خارج از دامنهٔ پذیرش‌اند.
- Database audit تا اینجا فقط migrationهای repository بوده است. برای «کل دیتابیس» باید اپراتور inventory read-only از نصب واقعی/backup کلون‌شده (column type، view/trigger، متن‌های JSON و داده‌های legacy) بگیرد؛ این کار روی production انجام نشده و هیچ data migration انجام نشد.
- backup restore واقعی، rollback بعد از migration، upgrade از هر lineage پشتیبانی‌شده و XAMPP probe نیازمند اجرای staged/محلی توسط مالک محیط‌اند.
