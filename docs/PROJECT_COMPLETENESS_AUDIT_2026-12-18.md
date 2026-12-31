# ممیزی کامل‌بودن پروژه — ۱۸ دسامبر ۲۰۲۶

## نتیجهٔ روشن

**پروژه را نمی‌توان کامل یا آمادهٔ پذیرش نهایی اعلام کرد.** این نتیجه از فهرست نیازمندی‌ها و معیارهای پذیرش خود مخزن به‌دست می‌آید، نه صرفاً از جست‌وجوی TODO. baseline محصول هنوز پیش‌نویس است؛ دفتر traceability چند کار کد، ممیزی و محیطی را باز می‌داند؛ و ماتریس جاری ۳۰۱ route برای همهٔ فیلدهای امنیتی در وضعیت `PENDING_HANDLER_REVIEW`/`NOT_REVIEWED` است.

این ممیزی کد را اجرا و inventory را با اسناد مقایسه می‌کند؛ اما جایگزین تصمیم مدرسه، مرور امنیتی تک‌تک handlerها، QA دستی دستگاه یا اجرای سرویس/محیط واقعی نیست. «بدون TODO/FIXME» به‌تنهایی اثبات کامل‌بودن محصول نیست.

**دامنه‌ای که کاربر برای ادامه تأیید کرد:** همهٔ موارد `REQUIREMENTS_TRACEABILITY.md` به‌علاوهٔ قابلیت‌هایی که اسناد فعلی خارج از دامنه گذاشته‌اند (از جمله realtime، بانک سؤال و SSO/LTI/SCORM). این دامنه به backlog مستند فعلی محدود است، نه هر قابلیت قابل تصور. سیاست کاربر: قابلیت‌های نیازمند قاعدهٔ مدرسه باید configurable و تا تصویب غیرفعال بمانند؛ هیچ مقدار رسمی حدس زده نشود.

## شواهد اجرای همین مرور

| بررسی | نتیجه | دامنه/محدودیت |
|---|---:|---|
| `vendor/bin/phpunit --no-progress` | ۳۵۰ تست / ۵٬۹۲۳ assertion — OK | آخرین اجرای مستقیم ثبت‌شده روی PHP 8.4.29 و SQLite؛ MariaDB را ثابت نمی‌کند |
| `npm run test:e2e` | ۱۰/۱۰ — موفق | Playwright Chromium، یک worker؛ مسیرهای ثبت‌نام، آزمون، پیام، نمره، پرداخت، mobile shell و axe مشخص؛ تمام صفحات/حالت‌ها یا UI roster را پوشش نمی‌دهد |
| `npm run typecheck` | موفق | TypeScript فقط |
| `npm run check:time-format` | موفق: ۲۵۰ فایل، ۳ locale | فقط قاعدهٔ قالب زمان |
| `npm run build` | موفق در اجرای بلافاصلهٔ قبل از این مرور | Vite build؛ production deployment نیست |
| PHP lint | ۳۳۴ فایل — موفق | syntax، نه رفتار |
| `bash -n` | ۱۳ فایل — موفق | syntax اسکریپت‌ها، نه اجرای عملیات |
| ماتریس API | ۳۰۱ route | تمام ۳۰۱ ردیف: نقش مجاز/ممنوع، permission، ownership، tenant، state constraint و deny tests هنوز pending هستند |
| MariaDB/Redis/provider/production-like | اجرا/تأیید نشده در این مرور | گیت جداگانهٔ محیطی |

## باقیمانده‌های کدنویسی یا یکپارچه‌سازی

1. **Roster (UI وصل شد؛ یک باقیماندهٔ API):** `resources/js/RosterWorkflow.tsx` پیش‌نمایش، تأیید با عبارت `APPLY ROSTER`، تاریخچه و برگشت با `ROLLBACK ROSTER` را به صفحهٔ کلاس‌ها وصل می‌کند؛ فرم CRUD دیگر دانش‌آموز تازه تخصیص نمی‌دهد. تست E2E `school manager changes a classroom roster only through preview...` موفق است. باقیمانده: endpointهای `POST/PUT /admin/classrooms` هنوز `student_ids` را می‌پذیرند؛ بستن کامل این مسیر API تغییر قرارداد است و به تأیید نیاز دارد. UI باید preview قابل مشاهده، تأیید آگاهانه، تاریخچه و rollback مشروط داشته باشد و مسیرهای قدیمی نتوانند همان mutation را بی‌تأیید انجام دهند.
2. **سال تحصیلی و import/انتقال:** ایجاد سال جدید، import گروهی با preview و گزارش خطا، idempotency، history و rollback روی دادهٔ واقعی‌نما/end-to-end هنوز بسته نشده است. backend انتقال roster به‌تنهایی معادل import یا workflow کامل سال تحصیلی نیست.
3. **خانواده و اسناد:** قابلیت‌های موجودی از ثبت‌نام/مدرک/appeal پشتیبانی می‌کنند، اما traceability «portal کامل خانواده» را پذیرفته‌شده نمی‌داند؛ گردش کامل self-service، خطاها، مالکیت و acceptance هنوز باید بسته شود.
4. **CSV/XLSX عمومی:** وجود خروجی/ورودی‌های محدود در چند ماژول به معنی قرارداد عمومی برای import/export امن، validation، preview، خطاهای هر ردیف، حجم، tenant-scope و rollback نیست.
5. **Rubric و grade workflow نسخه‌دار:** دفتر نمره و snapshotهای موجود، rubric/فرمول تأییدشده و اصلاح کامل نسخه‌دار برای هر workflow را اثبات نمی‌کنند. فرمول آموزشی نباید حدس زده یا رسمی فرض شود.
6. **Delivery receipts/retry/consent:** delivery برخی notificationها وجود دارد؛ معیار کامل رسید، retry/backoff، رضایت/ترجیح گیرنده و گزارش نتیجه هنوز باز است.
7. **Ledger مالی/refund/dual approval:** صورتحساب/پرداخت وجود دارد، اما دفتر رخداد مالی غیرقابل‌تغییر، refund/void و تفکیک تأیید دوگانه به معیار کامل نیاز دارند؛ سیاست مالی نباید از طرف توسعه‌دهنده ساخته شود.
8. **گسترش security coverage:** ۳۰۱ endpoint در CSV فهرست شده‌اند ولی هر ردیف هنوز review نشده؛ تست‌های موجود موضعی‌اند و پوشش deny/no-mutation/no-leak برای هر action و ترکیب tenant/role را تضمین نمی‌کنند.

## مواردی که بدون تصمیم مالک نباید قطعی/فعال شوند

- نقش‌ها و مجوزهای نهایی، مقطع/پایه/رشته و سال/تقویم مدرسه.
- انتخاب workflowهای MVP و پذیرش end-to-end.
- قواعد رسمی ثبت‌نام، حضور، نمره/rubric و انتشار کارنامه.
- حذف پرونده/appeal/action history و retention/cascade.
- ارز، مالیات، refund و dual approval.
- locale/timezone هر tenant و دادهٔ مرجع.

پیشنهاد امن: موتورهای لازم به‌صورت policy/configurable ساخته شوند، اما تا ثبت مصوبه غیرفعال یا غیررسمی بمانند. این حالت «قابلیت پذیرفته‌شده و کامل» محسوب نمی‌شود؛ یک گیت شفاف برای جلوگیری از حدس‌زدن سیاست است.

## گیت‌های عملیاتی/پذیرش باز

- اجرای واقعی workflow CI روی نسخه‌های پشتیبانی‌شدهٔ MariaDB و Redis، migration/upgrade/rollback و آزمون race/concurrency.
- provider sandbox برای SMS/پرداخت/ربات و آزمون امضا، timeout، retry، idempotency و reconciliation.
- build/package smoke و بازسازی deterministic artifact در CI با Composer production dependencies.
- backup رمزگذاری‌شده و restore drill، upgrade از lineage مورد پشتیبانی روی clone، readiness و deployment staging.
- XAMPP/Apache web-SAPI/Sodium probe توسط مالک محیط.
- QA دستی iOS/Android، landscape، keyboard، zoom، screen reader، فرم‌ها و تمام صفحه‌های مجاز؛ E2E headless جایگزین آن نیست.
- inventory دیتابیس نصب واقعی/backup کلون‌شده؛ هیچ دادهٔ production در sandbox قابل فرض یا استفاده نیست.

## وضعیت خروجی

- **کامل‌بودن قابلیت‌های مصوب:** قابل اعلام نیست؛ baseline هنوز امضا نشده.
- **کامل‌بودن همهٔ موارد backlog موجود:** خیر؛ موارد کد/یکپارچه‌سازی بالا باز هستند.
- **صحت اجراهای محلی:** suiteهای ذکرشده pass هستند؛ این فقط شواهد محیط محلی است.
- **آمادگی production / ادعای بدون ایراد:** اثبات نشده و اعلام نمی‌شود.

## مراجع

- `docs/PRODUCT_BASELINE.md` — baseline و workflowهای پیشنهادیِ منتظر تصویب.
- `docs/REQUIREMENTS_TRACEABILITY.md` — وضعیت REL/SEC/DATA/PRIV/OPS/INT/UX/PERF/DOC و gateها.
- `docs/IMPLEMENTATION_FOLLOWUP_2026-12-18.md` — پیگیری جاری و roster.
- `docs/access-handler-matrix.csv` — ۳۰۱ route، همگی نیازمند handler review.
- `docs/MOBILE_FIRST_FOLLOWUP_2026-12-18.md` و `docs/QA_HANDOFF.md` — محدودیت‌های دستگاه/محیط.
