# وضعیت پیشرفت کدنویسی مدرسه‌یار — ۱۸ دسامبر ۲۰۲۶

## وضعیت جاری ادامهٔ توسعه — دفتر نمره، گزارش کارنامه و سیاست غیبت مکرر

- **دفتر نمره و کارنامهٔ نسخه‌دار با بازبینی مستقل کدنویسی شد:** migrationهای versioned profile/assessment/entry/snapshot/review، APIها، feature gate `grades`، tenant scope، مجوز مدیر/معلم تخصیص‌یافته، audit، کنترل revision و roster کامل. Snapshot پس از ثبت immutable می‌شود؛ ناشر حق تأیید نسخهٔ خودش را ندارد، بازبین مستقل تأیید یا رد نهایی با دلیل انجام می‌دهد و فقط نسخهٔ تأییدشده به دانش‌آموز/سرپرست می‌رسد.
- محاسبه از ارزیابی‌های منتشرشده، نمره را به مقیاس profile نرمال و میانگین/وزن/rounding را اعمال می‌کند. غیبت/موجه/ارزیابی‌نشده صفر فرض نمی‌شوند؛ گزارش ناقص قابل preview است اما انتشار snapshot ناقص ممنوع است. دانش‌آموز و سرپرست از صفحهٔ «کارنامه‌های من» فقط ردیف‌های خود/فرزندان مرتبط را می‌بینند؛ CSV قابل دانلود است و چاپ A4 مرورگر امکان Save as PDF می‌دهد.
- قواعد رسمی نمره‌دهی ایران همچنان hard-code نشده‌اند؛ snapshot گزارش مدرسه‌ای است و به‌تنهایی تأیید حقوقی مقررات یا اعتبار رسمی را اثبات نمی‌کند. CSV قابل دانلود با audit و scope نقش پیاده‌سازی شده؛ چاپ A4 مرورگر امکان Save as PDF دارد. workflow تأیید رسمی مستقل و ruleset/test vectorهای مصوب سال/دوره باقی‌اند.
- برای غیبت مکرر، migration/model سیاست مدرسه و event، API تنظیم و پیش‌نمایش هشدارها و کارت UI افزوده شد. تنظیمات شامل فعال‌سازی، پنجرهٔ روز، آستانه، واحد روزهای متمایز/جلسه‌ها، لحاظ‌کردن موجه و وزن تأخیر، نوع پیگیری (فقط گزارش/اعلان سرپرست/مدیر/هر دو) و cooldown است. پس از ثبت نهایی حضور، سیاست ارزیابی می‌شود؛ اعلان‌ها tenant-scoped، deduplicated با cooldown و تابع notification rules مدرسه‌اند؛ event و اقدام ممیزی می‌شوند. غیبت موجه به‌صورت پیش‌فرض شمرده نمی‌شود و آستانهٔ پیش‌فرض غیرفعال است. جزئیات کامل در ادامهٔ این سند و `AttendanceRepeatedAbsencePolicyTest.php` است.
- پژوهش مقررات در `docs/IRAN_GRADING_RULES_RESEARCH.md` نگهداری می‌شود. چون متن کامل/ابلاغ رسمی جاری بعضی اصلاحیه‌ها در دسترس نبود، هیچ فرمول ارزشیابی در موتور نمره‌دهی hard-code نشده است.
- اعتبارسنجی نهایی (PHP 8.4 / PHPUnit 12.5): suite کامل **۲۷۳ تست / ۴۵۷۳ assertion، بدون شکست** (با warningهای PHPUnit)؛ `GradebookApiTest` **۵ تست / ۱۵۷ assertion**؛ PHP lint سراسری **۲۶۳ فایل**؛ typecheck/build موفق؛ Playwright **۷/۷ E2E** موفق، شامل حریم خصوصی CSV و بازبینی مستقل کارنامه. هشدار chunk اصلی Vite بیش از ۵۰۰ kB باقی است. MariaDB client/server در محیط حاضر در دسترس نبود؛ upgrade/rollback واقعی MariaDB انجام نشده است. فایل `.env` خالیِ موقت حذف شد.
- **پروندهٔ انضباطی:** migration/مدل برای ثبت رخداد، API ایجاد/ویرایش/فهرست، audit، و policy دیدپذیری نقش‌محور با سطوح none/summary/full پیاده شده است. پیش‌فرض deny است؛ مدیران مدرسه full دارند؛ معلم به کلاس‌های تخصیص‌یافته محدود می‌شود؛ دانش‌آموز/سرپرست فقط رکوردهای مرتبط را می‌بینند؛ سطح summary در سرور شرح/اقدام را حذف می‌کند. تنظیم و ثبت پرونده رابط فارسی دارد. تست privacy/redaction و tenant روی SQLite سبز است. export/گزارش‌های تحلیلی پرونده هنوز اضافه نشده.
- هنوز بازند: تأیید رسمی مستقل/قواعد مصوب کارنامه، ماژول تغذیه و سایر نیازهای product backlog. مسیر snapshot، مشاهدهٔ شخصی، CSV و چاپ/Save as PDF پیاده شده‌اند؛ جزئیات در `docs/GRADEBOOK_IMPLEMENTATION_BACKLOG.md` است.

- حمل‌ونقل مدرسه: migration/مدل‌ها، feature flag و مجوزهای `transport.manage`/`transport.roster`، API tenant-scoped برای وسیله/مسیر/ایستگاه/راننده/تخصیص/فهرست روزانه، پنل React فارسی، و مشاهدهٔ دانش‌آموز/سرپرست پیاده شد. ظرفیت برای بازهٔ زمانی تخصیص بررسی می‌شود؛ تعویض وسیلهٔ مسیر دارای تخصیص فعال مسدود است. مکان‌یابی GPS زنده عمداً وجود ندارد. اطلاع‌رسانی تأخیر/غیبت، MariaDB upgrade و E2E مستقل این ماژول هنوز انجام/تأیید نشده‌اند.
- حضور و غیاب: علاوه بر ثبت نهایی/اصلاح/audit و سوابق دانش‌آموز/سرپرست، گزارش تجمیعی محدود به کلاس/بازه و سیاست غیبت مکرر تنظیم‌پذیر وجود دارد. policy مدرسه شامل پنجره، آستانه، شمارش روز/جلسه، وزن تأخیر، لحاظ‌کردن موجه، اعلان انتخابی و cooldown است؛ پیش‌فرض غیرفعال بوده و اقدام انضباطی/محدودسازی خودکار انجام نمی‌شود. اجرای سیاست و آزمون‌های Feature در suite فعلی سبزند.
- کتابخانه: فهرست عنوان/نسخه با بارکد، وضعیت نسخه، امانت/تمدید/عودت، جست‌وجوی دانش‌آموز، فهرست امانت مدیر و تاریخچهٔ محدود به student/guardian اضافه شد؛ جریمه عمداً وارد نشده چون سیاست مدرسه مصوب نیست.
- سه ماژول حضورغیاب، کتابخانه و حمل‌ونقل feature flag، permission catalog، route security inventory و تست Feature دارند. **آخرین اعتبارسنجی کامل:** PHPUnit **۲۵۹ تست / ۴۰۵۹ assertion، موفق** (PHP 8.4.29 / PHPUnit 12.5.50). تست‌های هدفمند attendance/security/feature: **۱۰ تست / ۱۴۸۷ assertion، موفق**. PHP syntax lint سراسری روی **۲۴۰ فایل PHP** موفق؛ `npm run typecheck` و `npm run build` موفق. Playwright **۵/۵ تست E2E موجود** موفق شد (این مجموعه هنوز UI حمل‌ونقل و گزارش جدید حضورغیاب را پوشش نمی‌دهد). PHPUnit migrationها را با SQLite اجرا می‌کند؛ rollback و MariaDB/upgrade تأیید نشده‌اند.
- Vite build موفق است اما هشدار advisory اندازهٔ chunk می‌دهد؛ در build اخیر chunk اصلی **۵۶۶٫۱۰ kB** بود (gzip **۱۵۳٫۱۰ kB**).

## جمع‌بندی اجرایی

مدرسه‌یار یک محصول چندسازمانی با هسته‌ی backend Laravel و رابط React/TypeScript گسترده است. قابلیت‌های اصلی متعددی در هویت و OTP، ثبت‌نام خانواده، کنترل‌های tenant، کلاس/گفت‌وگو، دوره و تکلیف، آزمون، اعلان، گزارش، audit و پرداخت پیاده شده‌اند. بااین‌حال کد موجود، آزمون‌های فعلی و build موفق به‌تنهایی اثبات نمی‌کنند که تمام نیازمندی‌های محصول تکمیل، در محیط production امن، یا آماده‌ی بهره‌برداری‌اند.

**درصد تکمیل کل محصول: N/A (درصد معتبر و قابل‌ممیزی در دسترس نیست).** در workspace بک‌لاگ کامل نیازمندی‌ها با معیار پذیرش و وزن‌دهی مصوب وجود ندارد. بنابراین صورت/مخرج معتبری برای محاسبه‌ی درصد کل نداریم و تعداد فایل، route، تست یا assertion را جایگزین آن نمی‌کنیم.

## شواهد و دامنه‌ی اعتبارسنجی

| شاخص | نتیجه‌ی ثبت‌شده | تفسیر و محدودیت |
|---|---:|---|
| PHPUnit کامل | **۲۵۹ تست، ۴۰۵۹ assertion، موفق** (PHP 8.4.29 / PHPUnit 12.5.50) | اجرای کامل ۱۸ دسامبر پس از گزارش حضورغیاب؛ suite روی SQLite حافظه‌ای تکیه دارد. این عدد پوشش همه‌ی نیازمندی‌ها یا endpointها نیست. |
| PHP syntax lint | **۲۴۰ فایل، بدون خطا** | sweep جاری روی `app/`, `bootstrap/`, `config/`, `database/`, `routes/`, `tests/`, `ops/` و `artisan` اجرا شد؛ lint صحت منطق یا سازگاری DB را اثبات نمی‌کند. |
| Shell syntax lint | **۱۱ اسکریپت، بدون خطا** | `bash -n` برای اسکریپت‌های `ops/` و `docker/`. |
| Frontend typecheck | **موفق** (`npm run typecheck`) | در اجرای نهایی همین ممیزی. |
| Frontend production build | **موفق** (`npm run build`, Vite 7.3.8) | build موفق؛ هشدار advisory اندازه‌ی chunk اصلی باقی است. |
| Browser E2E | **۵/۵ آزمون موفق** | اجرای Playwright با PHP 8.4.29؛ جریان‌های موجود و کنترل WCAG، اما UI تازهٔ حمل‌ونقل و گزارش حضورغیاب را پوشش نمی‌دهد. |
| API route/controller inventory | **routeهای ثبت‌شده در guardهای خودکار** دارای exposure class، middleware boundary و test anchor هستند | آزمون inventory در suite جاری سبز است؛ این traceability ضمانت ممیزی دستی تک‌تک branchها یا همه‌ی ترکیب‌های role×tenant نیست. |
| Permission matrix | **کاتالوگ مجوز و contract tests موجود است** | پوشش هدفمند کلیدها وجود دارد؛ exhaustive همه‌ی verbها، نقش‌ها، tenantها و ترکیب‌ها نیست. |

**روش اجرای PHP در این بازبینی:** PHP 8.4.29 از مسیر versioned همراه با extensionهای لازم اجرا شد. آخرین اجرای PHPUnit کامل **۲۵۹ تست / ۴۰۵۹ assertion** را گذراند؛ lint سراسری روی **۲۴۰ فایل PHP** و lint تکمیلی فایل‌های تغییریافته موفق بود؛ `bash -n` روی **۱۱ اسکریپت** نیز موفق بود. `npm run typecheck`, `npm run build` و **۵ آزمون Playwright E2E** نیز موفق شدند. اجرای MariaDB، Redis، provider واقعی و deployment production انجام/تأیید نشده‌اند.

## شاخص‌های درصدی — تعریف دامنه و مخرج

- **کل LMS: N/A.** فهرست نیازمندی‌های کامل و وزن‌دار و معیار «Done» برای هرکدام تعریف نشده؛ درصدی مثل ۸۰٪، در وضعیت فعلی، دقیق جلوه می‌کند اما مبنای قابل‌رسیدگی ندارد.
- **هفت مورد مشخص‌شده در چرخه‌ی محدود tenant-audit: ۷/۷ مورد = ۱۰۰٪ بسته‌شدن همان فهرست محدود.** مخرج، فقط هفت workstream ثبت‌شده است: (۱) خانواده/مدرک/درخواست‌ها، (۲) شمارش گزارش پیام، (۳) grading و پاسخ‌های آزمون، (۴) auto-submit تلاش منقضی، (۵) اعتبار link-token ربات در برابر revoke/انقضای عضویت، (۶) اعلان آزمون/یادآوری به خانواده‌ی هم‌tenant، و (۷) peer picker و enrollment کلاسِ mislinked. «بسته‌شدن» یعنی برای آن مورد مشخص اصلاح و regression ثبت شده؛ این عدد **نه درصد Phase 2، نه درصد tenant security و نه درصد کل LMS** است.
- **۲۵۹/۲۵۹ تست فعلی سبز = ۱۰۰٪ نتیجه‌ی همین اجرای suite (۴۰۵۹ assertion).** مخرج فقط تست‌های موجود/اجراشده است و درباره‌ی نیازمندی‌های آزمون‌نشده چیزی نمی‌گوید.
- **آمار تاریخی inventory:** در snapshot پیش از افزودن مسیرهای جدید، ۱۶۵/۱۶۵ route دارای assertion middleware بودند. این نتیجه فقط همان snapshot و معیار محدود middleware inventory است؛ نه آزمون authorization همه‌ی handlerها و نه ممیزی امنیتی جامع. guard جاری inventory نیز در suite فعلی سبز است.

## وضعیت قابلیت‌ها و باقیمانده‌ی قابل‌مشاهده

| حوزه | آنچه در کد/آزمون موجود است | کار باقی‌مانده / مرز اطمینان |
|---|---|---|
| چندسازمانی و tenant isolation | حل context سازمان/نقش، active-account/membership gates، تست inventory middleware و regressionهای cross-tenant برای چند مسیر مهم | ممیزی تک‌تک handlerها و روابط query، matrix کامل role×endpoint×tenant×operation و callback/webhook مستقل هنوز باز است. |
| نقش‌ها و مجوزها | allowlist نقش/مجوز، جداسازی platform admin، permission contract و تست‌های هدفمند برای ۲۲ کلید و ۷ نقش مدیریتی منتخب | ماتریس کامل همه‌ی endpointها و ترکیب نقش/مجوزها وجود ندارد؛ تست هدفمند معادل اثبات جامع نیست. |
| ورود، OTP، خانواده و ثبت‌نام | OTP، انتخاب حساب شماره‌ی مشترک، reset/change phone، claim، پرونده و جریان اصلاح/ارسال دوباره، مدارک خصوصی و کنترل‌های ثبت‌نام | مرور E2E برای همه‌ی حالت‌ها، شماره‌های مشترک و provider واقعی پیامک انجام نشده؛ استعلام بیرونی هویت/مدرک وجود ندارد. |
| پرونده‌ی حساس | ذخیره‌سازی رمزگذاری‌شده، کنترل read/review، پنهان‌سازی payload معمولی و audit | مرور امنیتی/retention و تعیین سیاست قانونی/سازمانی لازم است؛ تأیید پزشکی/استعلام بیرونی وجود ندارد. |
| کلاس و گفت‌وگو | کلاس/بخش/رشته، تخصیص معلم و roster، scope گفت‌وگو و پیوست خصوصی، regressionهای حریم خصوصی و cross-tenant | upgrade روی MariaDB و E2E مرورگر انجام نشده؛ realtime/WebSocket و retention محتوا در دامنه‌ی فعلی نیستند. پیام گزارش‌شده برای رسیدگی در اختیار `comms.moderate` است؛ انطباق این استثنا با سیاست نهایی privacy باید تصمیم‌گیری شود. |
| پیام‌رسانی و اعلان | ruleهای کانال، queue/scheduler، adapterهای SMS/bot و تست‌های داخلی | provider sandbox/واقعی، webhook واقعی، idempotency/retry چند worker و پایش عملیاتی تأیید نشده‌اند. |
| پرداخت | checkout، verify، idempotency، ledger، callback و reconcile؛ تست workflow با HTTP fake و محدودیت tenant | زیبال/زرین‌پال واقعی یا sandbox، callback عمومی/TLS، merchant، ارز/واحد و runbook عملیات مبهم آزمایش نشده‌اند. |
| یادداشت و یادآوری | API/UI و recurrence، قید tenant و تست‌های هدفمند | scheduler/worker واقعی، رفتار هم‌زمانی و E2E نقش‌ها بررسی نشده است. |
| دوره، محتوا و تکلیف | چرخه‌ی API/UI برای دوره/درس/ثبت‌نام/پیشرفت/تکلیف، فایل خصوصی و revision؛ regressionهای tenant | چرخه‌ی کامل دانش‌آموز-معلم در مرورگر، داده‌ی حجیم و DB هدف تست نشده‌اند. |
| آزمون | ساخت/ویرایش پیش‌نویس، policy ناوبری، attempt، grading/import و regressionهای مالکیت/tenant | E2E، رفتار در بار/هم‌زمانی و حوزه‌هایی چون bank/rubric یا proctoring (که اکنون در محصول نیستند) باز است. |
| گزارش و audit | گزارش‌های tenant/role scoped، CSV، audit event/hash و تست‌های هدفمند | کامل‌بودن event coverage، retention، کارایی داده‌ی حجیم و backup/restore production اثبات نشده‌اند. |
| React UI | صفحات اصلی متصل به API؛ typecheck/build و پنج آزمون Playwright E2E موفق | این پنج مسیر، همه‌ی نقش‌ها، صفحه‌های خطا/خالی/loading یا تمام workflowها را پوشش نمی‌دهند. |
| استقرار و عملیات | Docker/Compose و راهنمای secret/storage/queue موجود؛ `composer.lock` در workspace حاضر است | staging/deploy واقعی، MariaDB/Redis، TLS/domain، secrets، backup/restore، monitoring، rollout و rollback تأیید نشده‌اند. |

## اولویت‌های ادامه‌ی کار

1. توافق صریح درباره‌ی دسترسی به پیام‌های گزارش‌شده برای `comms.moderate` در برابر سیاست privacy و افزودن تست نهایی.
2. تعریف backlog/acceptance criteria وزن‌دار؛ پس از توافق، گزارش درصد کل را با فهرست، مخرج و وضعیت مدرک‌دار محاسبه کنید.
3. تکمیل مرور route/controller به‌صورت قابل‌ردیابی: endpoint، actor/role، tenant relation، عملیات read/write، تست مثبت/منفی و وضعیت.
4. اجرای تست migration/upgrade/rollback روی کپی ایمن MariaDB هم‌نسخه‌ی production؛ آزمون restore و بررسی داده‌ی موجود.
5. E2E مرورگر برای ثبت‌نام تا تأیید، ورود و تغییر شماره، کلاس/گفت‌وگو، تکلیف/آزمون، گزارش و پرداخت.
6. آزمون کنترل‌شده‌ی sandbox providerها؛ callback تکراری/مبهم، timeout، retry، webhook، credential و reconcile.
7. deployment rehearsal با TLS، secret management، worker/scheduler، backup/restore، monitoring و rollback.

## روش به‌روزرسانی این گزارش

نتایج موفق و ناموفق باید همراه تاریخ، نسخه/محیط، فرمان و دامنه ثبت شوند. شمارنده‌های تاریخی audit را نباید به‌عنوان وضعیت جاری برداشت کرد؛ وضعیت جاری در جدول «شواهد» این سند و سربرگ وضعیت جاری `IMPLEMENTATION_AUDIT.md` مرجع است. فایل `IMPLEMENTATION_PLAN.md` برنامه و ریسک‌های باز را نگه می‌دارد؛ `README.md` دستورالعمل استفاده است، نه گواهی production readiness.


## تکمیل گزارش تجمیعی حضورغیاب — ۱۸ دسامبر ۲۰۲۶

- endpoint `GET /api/attendance/report` و پنل گزارش در صفحهٔ حضورغیاب افزوده شد؛ مدیر/دارندهٔ مجوز دید tenant و معلم فقط کلاس‌های تخصیص‌یافته را گزارش می‌گیرد. فیلترها: تاریخ شروع/پایان الزامی، کلاس اختیاری، کل روز/شمارهٔ زنگ اختیاری؛ نتایج فقط از جلسه‌های نهایی‌شده‌اند و نام/شمارهٔ دانش‌آموز، کلاس، تعداد رکورد، غیبت‌های جلسه‌ای و روز متمایز، تأخیر، موجه و حضور را با صفحه‌بندی نشان می‌دهند. والد/دانش‌آموز دسترسی گزارش مدیریتی ندارند و سابقهٔ شخصی محدودشان بدون تغییر باقی ماند.
- **سیاست غیبت مکرر (آستانه، اطلاع‌رسانی، موجه/غیرموجه و پیگیری)** هنوز از سوی مالک محصول مشخص نشده؛ گزارش، عدد/قاعدهٔ تنبیهی یا اعلان خودکار حدس نمی‌زند.
- اعتبارسنجی پس از این تغییر: suite کامل **۲۵۹ تست / ۴۰۵۹ assertion OK**؛ subset attendance/security/feature **۱۰ تست / ۱۴۸۷ assertion OK**؛ typecheck و build موفق. E2E فعلی پنل گزارش را پوشش نمی‌دهد.

## تکمیل ماژول حمل‌ونقل — ۱۸ دسامبر ۲۰۲۶

- خطای eager-load closureها (type-hint نادرست `Builder` به‌جای relation) اصلاح شد؛ سه تست `TransportApiTest` سبز هستند. endpoint فهرست وسایل فعال برای انتخاب در مسیر و picker رانندهٔ فعال هم‌مدرسه افزوده شد. رابط Transport به ناوبری/route guard و client API متصل است؛ مدیر مسیر/وسیله می‌سازد، دانش‌آموز تخصیص می‌دهد/لغو می‌کند و فهرست روزانه را ثبت می‌کند؛ معلم/کارمند می‌تواند فقط مسیرهای مجاز خود را ببیند/عملیات کند؛ دانش‌آموز/سرپرست فقط تخصیص مرتبط را می‌بیند.
- قواعد ظرفیت بازه‌ای تخصیص بررسی می‌شوند؛ یک تست تخصیص متوالی پس از پایان سرویس و جلوگیری از تعویض وسیله با تخصیص فعال را پوشش می‌دهد.
- نتیجهٔ suite کامل پس از این تغییر **۲۵۹ تست / ۴۰۴۱ assertion OK**؛ typecheck و build موفق؛ هشدار chunk اصلی Vite باقی است. هنوز تأیید نشده: E2E مرورگر، اجرای واقعی MariaDB/upgrade، اعلان والد برای تأخیر/غیبت و GPS زنده (فعلاً خارج از پیاده‌سازی).

## کدنویسی این مرحله: مدیریت سازمان‌های مدیر سامانه

- جایگزین فرم قبلیِ ورود دستی ULID مدیر اولیه شد: صفحه‌ی مدیر سامانه اکنون جست‌وجوی server-side حساب فعال با نام/ایمیل، انتخاب مدیر اولیه، ثبت سازمان، جست‌وجو و فیلتر وضعیت با صفحه‌بندی، ویرایش نام/دامنه و فعال/معلق/بسته‌کردن tenant را در همان جریان دارد؛ سازمان معلق/بسته قابل ورود نیست ولی از صفحه‌ی مدیریت قابل بازیابی است.
- endpoint جدید `GET /api/platform/users` فقط برای platform admin است و داده‌ی حداقلی `id/name/email` را برمی‌گرداند؛ حساب‌های غیرفعال و platform adminها از گزینه‌ی مدیر اولیه حذف می‌شوند و national ID/phone/credentials پاسخ داده نمی‌شود. ایجاد tenant نیز حساب platform admin را به نقش tenant تبدیل نمی‌کند؛ session context هنگام ورود به پنل مدیر سامانه پاک‌سازی می‌شود و امکان تعلیق/فعال‌سازی سازمان با audit پوشش دارد.
- **۹ آزمون Feature جدید / ۴۹ assertion** شامل جست‌وجو/فیلتر وضعیت سازمان، صفحه‌بندی directory، حداقل‌سازی داده‌ی user picker، wildcardهای جست‌وجو، ایجاد اتمیک tenant+admin+audit، منع تخصیص مدیر سامانه، منع دسترسی member عادی، تعلیق/فعال‌سازی tenant با audit و رد تعلیق tenant context جاری است.
- اعتبارسنجی کامل پس از این کدنویسی: PHPUnit **۱۷۶ تست / ۱۸۶۱ assertion، OK**؛ `php -l` روی **۱۸۱ فایل** موفق؛ middleware inventory **۱۵۱ route / ۴۶۲ assertion**؛ `npm run typecheck` و `npm run build` موفق (Vite، ۴۴ ماژول).
- محدودیت باقی: تست browser/E2E واقعی و DB production برای این UI/API اجرا نشده؛ رفتار backend در PHPUnit/SQLite و frontend با typecheck/build بررسی شده است.

## ادامه‌ی ممیزی امنیت و قابلیت اطمینان (۱۸ دسامبر ۲۰۲۶)

- CSV ممیزی در برابر فرمول‌های آغازشونده پس از فاصله و whitespace یونیکد امن شد؛ تست نام actor مخرب را در CSV خروجی پوشش می‌دهد.
- پاسخ پیشرفت درس با `upsert` روی کلید یکتای درس/دانش‌آموز به‌روزرسانی و رویداد audit در همان تراکنش ثبت می‌شود؛ rollback در صورت شکست audit آزموده شد.
- فهرست دوره/آزمون برای دانش‌آموز/سرپرست دیگر آرایه‌ی audience دارای شناسه‌ی دانش‌آموزان دیگر را افشا نمی‌کند. نمای فهرست آزمون براساس نقش انتخاب‌شده عمل می‌کند و تقویم در نقش‌های student/guardian فقط پرونده‌های همان نقش را لحاظ می‌کند.
- metadata داخلی صورتحساب فقط برای نقش دارای دسترسی کامل مالی برگردانده می‌شود؛ guardian/student دسترسی مجاز به invoice را حفظ می‌کنند ولی metadata حذف است.
- نمره‌دهی تکلیف و audit آن اتمیک شدند؛ شکست audit تغییر نمره را rollback می‌کند.
- حذف مدرک خانواده ابتدا مسیر فایل را در صف durable ثبت می‌کند، سپس حذف فوری را تلاش می‌کند؛ خطای storage فایل را در صف نگه می‌دارد. سرویس/فرمان `private-files:prune-queue` برای retry هر پنج دقیقه زمان‌بندی شده و اجرای زمان‌بندی با `CACHE_STORE=array` تأیید شد.
- اعتبارسنجی نهایی همان مرحله در ۱۸ دسامبر: PHPUnit **۲۰۳ تست / ۲۰۳۸ assertion، OK**؛ PHP lint روی **۱۶۷ فایل `app/` و `tests/`** موفق. این اعداد تاریخی‌اند و با نتیجه‌ی ۲۰ دسامبر در ابتدای این سند جایگزین شده‌اند.

## ممیزی کامل‌بودن سورس — ۱۸ دسامبر ۲۰۲۶

- نتیجهٔ آزمون کامل پس از اصلاح شکاف‌های inventory/مجوز و migration guard: PHPUnit **۲۴۷/۲۴۷، ۳۶۷۲ assertion**؛ PHP lint **۲۲۱ فایل**؛ Shell lint **۱۱ فایل**؛ typecheck/build موفق؛ Playwright **۵/۵**.
- `EndpointSecurityInventoryTest`, `FeatureModuleEnforcementTest`, `PermissionCatalogTest` و `TenantRouteMiddlewareTest` اکنون با کل API surface سبزند؛ inventory جاری **۱۶۵ API route و ۲۸ controller** است. این خودکارسازی traceability می‌دهد و ادعای بازبینی دستی/امنیتی همه‌ی branchها نیست.
- نقص‌های کشف‌شده در timetable permission، media signed-route feature/rate-limit/test map، دسترسی manager در نمای timetable، eager-load `organization_id` در attempt آزمون و contrast `.form-note` اصلاح شدند. جزئیات و مرزهای audit در `docs/SOURCE_COMPLETENESS_AUDIT.md`.
- جست‌وجوی نشانگرهای رهاشدگی و handlerهای خالی در کد اجرایی موردی پیدا نکرد. `vendor/bin/pint --test` اما **۱۹۷ اختلاف سبک در ۲۱۸ فایل** نشان می‌دهد؛ در این مرحله به‌دلیل تغییر انبوه غیرمنطقی، بازفرمت خودکار همه‌ی فایل‌ها انجام نشد.
- MariaDB/Redis، sandbox providerهای واقعی و deployment production همچنان خارج از اعتبارسنجی محلی هستند.
�تبارسنجی محلی هستند.

## ادامهٔ بازبینی — گردش اعتراض انضباطی (۱۸ دسامبر ۲۰۲۶)
- برای ماژول انضباط migration/مدل `disciplinary_appeals`، API ثبت توسط دانش‌آموز/سرپرست با scope خانواده/خود، فهرست درخواست‌های شخصی، صف مدیر و تعیین تکلیف یکتا با پاسخ رمزگذاری‌شده اضافه شد؛ ثبت و پاسخ audit می‌شوند و مسیر ثبت rate-limited است. رابط فارسی نمایش درخواست‌ها و وضعیت را فراهم می‌کند. تست‌های Feature شامل duplicate، cross-family، صف مدیر و عدم امکان تصمیم مجدد اضافه شده‌اند.
- اعتبارسنجی تکمیل شد: تست انضباط **۲ تست / ۴۷ assertion سبز**؛ تست migration بازبینی کارنامه **۱ / ۶ سبز**؛ suite کامل PHPUnit **۲۷۴ تست / ۴۶۳۰ assertion سبز**؛ PHP lint همهٔ فایل‌های `app/tests/migrations/routes/config`؛ `npm run typecheck` و `npm run build` موفق‌اند. سطح summary اکنون نام/شناسهٔ دانش‌آموز و کلاس را نیز حذف می‌کند. هشدار chunk اصلی Vite بیش از ۵۰۰ kB باقی است. MariaDB واقعی هنوز در دسترس نیست.
- **تکمیل E2E انضباطی:** fixture مجزا و Playwright جریان guardian → ثبت اعتراض → manager → تصمیم → مشاهدهٔ پاسخ سرپرست افزوده شد؛ اجرای کامل Playwright **۸/۸ موفق** است. صف مدیر اکنون فیلتر pending/all/accepted/rejected دارد تا تصمیم‌های قبلی پس از تعیین تکلیف قابل مشاهده بمانند.
- **تکمیل بعدی انضباط:** خروجی CSV حساس فقط برای مدیر/مجوز `discipline.manage`، tenant-scoped، audit‌شده، با سقف ۵۰۰۰ ردیف، BOM و حفاظت formula injection اضافه شد؛ ۳ تست انضباط **۵۹ assertion** سبز. سطح summary نیز شناسه/نام دانش‌آموز و کلاس را برنمی‌گرداند. suite کامل PHPUnit نهایی این برش: **۲۷۵ تست / ۴۶۵۱ assertion سبز**؛ Playwright کامل **۸/۸**؛ typecheck/build و lint موفق. باقی‌ماندهٔ قابل‌توجه: گزارش تحلیلی/retention انضباط، ماژول تغذیه با workflow عملیاتی/مالیِ تأییدشده، و اجرای migration روی MariaDB واقعی. هشدار chunk اصلی Vite پابرجاست.
- **برش جاری nutrition:** migration/model/API/UI فارسی برای پیش‌نویس/انتشار/لغو منوی وعده، cutoff/ظرفیت، رزرو tenant/family-scoped، لغو، ثبت تحویل، audit، feature flag `nutrition` و `nutrition.manage` پیاده شد. عمدی فقط رزرو است: قیمت/پرداخت/refund/ledger یا دادهٔ آلرژی/سلامت ایجاد نمی‌شود تا policy مدرسه/مالی/ایمنی غذا تعیین شود. مستند scope: `docs/NUTRITION_RESERVATION_SCOPE.md`.
- **اعتبارسنجی نهایی این برش:** PHPUnit کامل **۲۷۸ تست / ۴۸۱۱ assertion OK**؛ Playwright کامل پس از بهینه‌سازی chunk دوباره **۹/۹** سبز (E2E تغذیهٔ guardian/مدیر **۱/۱** در آن اجرا)؛ targeted nutrition **۲ تست / ۳۸ assertion**، migration rollback/upgrade **۱/۹**، PermissionCatalog **۷/۱۰۴**؛ PHP lint سراسری `app/tests/migrations/routes/config` و typecheck موفق. جداسازی `react-vendor`، bundle اصلی را به **348.46 kB (gzip 85.22 kB)** رساند و build بدون هشدار chunk است. CI شامل MariaDB 11.4 است: migrate fresh، rollback/reapply چهار migration آخر (شامل nutrition) و suite کامل PHPUnit؛ این job هنوز از این محیط قابل اجرا/مشاهده نیست و نتیجهٔ واقعی MariaDB باید از GitHub Actions تأیید شود.

- **کدنویسی تکمیلی، بدون اجرای تست طبق درخواست کاربر:** workflow پایدار پیگیری غیبت مکرر اضافه شد: migration `2026_12_18_000016_create_attendance_followup_workflow.php`، مدل‌های followup/action، endpointهای queue/create/update با tenant scope و محدودیت `attendance.manage`، assignment فقط به عضویت فعال، یادداشت/نتیجهٔ تماس رمزگذاری‌شده، تاریخچهٔ append-only و audit، و UI فارسی acknowledge/contact/resolve/refer/reopen. اصلاح محاسبه نیز eventهای قبلی را پس از تصحیح حضور دوباره ارزیابی می‌کند. ماتریس anchor و اسناد مربوطه به‌روزرسانی شدند. **هیچ PHPUnit/Playwright/lint/typecheck در این مرحله اجرا نشده است.**
- **موارد policy-gated باقی:** قواعد رسمی نمره نیازمند سند رسمی/شاخهٔ هدف و test vector تأییدشده؛ retention نیازمند بازهٔ مصوب؛ آستانهٔ cohort/درصدی، status سفارشی و escalation به تعریف مدرسه وابسته است. پرداخت/هزینه و آلرژی/دادهٔ سلامت تغذیه همچنان خارج از دامنهٔ مصوب باقی می‌مانند. اجرای CI واقعی MariaDB هنوز مشاهده نشده است.

- **هماهنگی چندبخشی در کدنویسی جاری:** `ClassroomRosterScope` بین حضورغیاب روزانه و دفترنمرهٔ بازه‌ای مشترک شد؛ Gradebook roster را از enrollmentهای هم‌پوشان با تاریخ بازه می‌گیرد، تغییر کلاس سابقهٔ enrollment را overwrite نمی‌کند، و session نهایی attendance هنگام مشاهده/اصلاح به roster ذخیره‌شدهٔ خودش متکی است. این از اختلاف roster جاری و تاریخی جلوگیری می‌کند.
- **اعلان‌های مدرسه‌ای:** migration `2026_12_18_000017_add_notification_rule_templates.php` و فیلدهای قالب به NotificationRule/تنظیمات اضافه شدند. NotificationDispatcher اکنون قالب عنوان/متن و کانال tenant را با allowlist شش placeholder محدود اعمال می‌کند؛ رویداد غیبت مکرر نام دانش‌آموز/تاریخ/کلاس را برای قالب فراهم می‌کند.
- **گزارش انضباط:** endpoint تجمیعی مدیر برای بازه/کلاس و تحلیل رخداد/دانش‌آموز یکتا/وضعیت/پیگیری معوق با audit و UI فارسی افزوده شد؛ خروجی تحلیل نام/شرح فردی ندارد.
- در این turn بنا به تأکید کاربر **هیچ تست، lint، typecheck یا build اجرا نشده است**. باقی policy-gatedها: سند/نسخهٔ رسمی قواعد نمره و subject catalog link، field/category permissions انضباط و مدت retention مصوب، و تعریف درصد/cohort/status/escalation attendance. موارد مالی/سلامت تغذیه عمداً خارج از scope باقی‌اند.


## کدنویسی ادامه‌ی backlog — ۱۸ دسامبر ۲۰۲۶ (QA عمداً اجرا نشده)

- خط `DateTimeImmutable` در `DisciplineController.php` بررسی بایتی شد: هر یک از دو نام کلاس یک backslash namespace دارد؛ سورس صحیح است و تغییر اضافی داده نشد.
- یک اشکال نوشتاری در metadata اعلان غیبت (`absent_count`) اصلاح شد.
- **Retention مدرسه‌ای:** migration `000018`، مدل/policy، API مدیریتی tenant-scoped، UI در تنظیمات مدرسه و command dry-run/اجرای gated افزوده شد. هر مدرسه مدت مجزای فایل خانوادگی/پیام حذف‌شده می‌دهد؛ null یا عدم تأیید، حذف خودکار را خاموش می‌کند؛ legal hold و پیام‌های دارای moderation report حفظ می‌شوند؛ audit به تفکیک tenant ثبت می‌شود. تنظیمات عمومی دو دسته از env/config برداشته شد. سند `docs/PRIVACY_RETENTION_POLICY.md`.
- **غیبت درصدی و escalation مدرسه‌ای:** migration `000019`، count/percentage threshold، محاسبهٔ درصد از فرصت‌های ثبت‌شدهٔ همان کلاس با سقف ۱۰۰٪، تا پنج سطح تشدید صعودی، action per-tier و cooldown عبوری برای escalation جدید افزوده شد. پیش‌فرض خاموش/report-only باقی است؛ انضباط یا محدودیت خودکار وجود ندارد. UI، preview، notification metadata و audit به‌روزرسانی شدند. event همچنان یک رکورد برای هر دانش‌آموز/سیاست دارد؛ نگهداری تاریخچهٔ جداگانه برای هر کلاس/سطح نیازمند طراحی بعدی است.
- پژوهش مقررات ارزشیابی به نتایج رسمی SCE/OERP و وضعیت بازنگری guide متوسطهٔ اول پیوست شد؛ mapping کامل رسمی/سالانهٔ همهٔ شاخه‌ها هنوز احراز نشده و قواعد ملی hard-code نشد.
- `PRODUCT_REQUIREMENTS_DRAFT.md` در جریان افزودن status به‌اشتباه overwrite شد؛ سپس به‌صورت پیش‌نویس جامع بر اساس README، backlogها و قابلیت‌های موجود بازسازی شد. لازم است مالک محصول آن را بازبینی کند.
- تست، lint، typecheck، build و E2E در این نوبت **اجرا نشدند** و نباید اجرا شوند؛ کاربر خودش سامانه را تست می‌کند. Migration/SQL/provider/behavior هنوز تأیید نشده‌اند.


## ادامهٔ اجرای backlog — پس از یکپارچه‌سازی migrationها (۱۸ دسامبر ۲۰۲۶، QA ممنوع)

- baseline واحد `database/migrations/create_lms_schema.php` پالایش شد: فیلدهای تاریخی افزودنیِ آزمون، قالب اعلان و درصد/escalation در همان `Schema::create`های جدول مقصد قرار گرفتند؛ `Schema::table`های جداگانهٔ این تغییرها حذف شد. شمار موجود در baseline: ۸۷ `Schema::create`، صفر `Schema::table`؛ مسیر migration همچنان فقط همین فایل را دارد.
- دامنهٔ تاریخچهٔ غیبت مکرر در policy مدرسه قابل انتخاب شد: هر کلاس، کل پایه در همان سال تحصیلی، یا همهٔ کلاس‌های دانش‌آموز. `scope_mode` در migration/API/UI و `scope_key` یکتای هر رخداد در مدل/سرویس پیاده شد؛ preview نیز با همین scope گروه‌بندی می‌کند. پیش‌فرض کلاس مستقل باقی است.
- دیدپذیری انضباطی گسترش یافت: نقش‌ها اکنون فهرست سفید دسته‌های رخداد و booleanهای گروه‌فیلد (هویت، کلاس، عنوان، شرح، اقدام، تاریخ پیگیری، زمان ثبت) دارند؛ اعمال فیلتر در پاسخ server-side، دستهٔ مجاز برای ثبت اعتراض، و پنهان‌کردن پیوند پرونده در myAppeals هنگام خارج‌شدن دسته از allowlist انجام شد. UI مدیر برای تنظیم دسته/فیلد اضافه شد و fixture تست Feature برای contract جدید به‌روزرسانی شد.
- هیچ تست، lint، typecheck، build، migration، rollback یا E2E اجرا نشده است. نتیجهٔ runtime/schema تغییرهای فوق نامعلوم است و باید فقط توسط کاربر بررسی شود.
- باقی‌ماندهٔ گیت‌شده: statusهای سفارشی حضورغیاب نیازمند taxonomy قابل‌تنظیم و سازگار با تاریخچه/نمایش کل سامانه است؛ retention مستقل سوابق تماس/انضباط هنوز باید با دوره/hold/تصویب دسته‌به‌دسته طراحی شود و purge خودکار نداشته باشد؛ mapping و امضای تأیید قواعد رسمی نمره و تفکیک override مدرسه‌ای/نسخهٔ نافذ هنوز نیازمند تکمیل است. scope مالی/سلامت تغذیه خارج از برش مصوب باقی می‌ماند.
