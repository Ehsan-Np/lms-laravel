# مدرسه‌یار — سامانه‌ی چندسازمانی مدرسه و LMS

پروژه بر پایه‌ی Laravel 13 و رابط React موجود در `resources/js/App.tsx` ساخته شده است. طراحی شامل چندمستاجری، نقش و عضویت سازمانی، پرونده‌ی خوداظهاری خانواده/دانش‌آموز، OTP والدین، اتصال ربات، ارتباطات، تکلیف و پیشرفت یادگیری، ممیزی سازمانی، آزمون و پرداخت‌های آنلاین است.

> **اعتبارسنجی workspace (این تغییر):** PHPUnit روی SQLite با **۳۱۳ تست و ۵٬۶۱۶ assertion**، PHP syntax lint روی **۳۱۸ فایل**، TypeScript typecheck و Vite production build موفق‌اند. آزمون Playwright، GitHub Actions و تمرین restore/deploy واقعی در این تغییر اجرا نشده‌اند. Wizard نصب `/install` و updater پنلی دو مسیر مستقل‌اند: نصب تازه فقط DB خالی را می‌پذیرد؛ updater برای releaseهای کامل همین پروژه است. این نتایج آمادگی production را به‌تنهایی اعلام نمی‌کنند.

## پیش‌نیازها

- Docker Engine و Docker Compose plugin برای پروفایل Docker (اختیاری؛ هاست اشتراکی provider-neutral است).
- برای lock فعلی: PHP 8.4.1+، Composer 2، Node.js 20.19+ یا 22.12+؛ CLI و PHP-FPM باید نسخه/extensionهای سازگار داشته باشند. Laravel 13 به‌تنهایی از PHP 8.3 پشتیبانی می‌کند، اما lock فعلی Symfony 8.2 را دارد و PHP 8.4.1+ می‌خواهد.
- خط پایه‌ی shared-host: MySQL 8.0.32+؛ MariaDB 11.4 در workflow CI پیکربندی شده، اما این نسخه در محیط جاری محلی اجرا نشده است. Redis برای پروفایل shared-host الزامی نیست؛ queue/cache/session می‌توانند از driver دیتابیس استفاده کنند.
- HTTPS عمومی برای callback درگاه و webhook ربات در production

## نصب آسان با wizard چندمرحله‌ای

برای **نصب تازه روی پایگاه‌دادهٔ خالی**، نسخهٔ جدید یک راهنمای فارسی در `/install` دارد: بررسی پیش‌نیازها، آزمون اتصال و خالی‌بودن پایگاه‌داده، اجرای migrationها، و ساخت مدیر سامانه و مدرسهٔ نخست. در نصب تازه، بازکردن ریشهٔ سایت (`/`) یا مسیرهای SPA در دامنه و localhost به‌طور خودکار به این راهنما می‌رود؛ پس از نصب موفق، برنامه عادی باز می‌شود. این wizard داده‌ها را پاک نمی‌کند و ابزار ارتقای نصب موجود نیست؛ ارتقا فقط طبق `docs/LEGACY_SCHEMA_UPGRADE.md` و روی clone امن انجام شود. جزئیات در `docs/INSTALLER.md` آمده است.

### شروع محلی با Docker Compose

```bash
cp .env.example .env
# فقط برای توسعهٔ محلی؛ secretهای production باید از secret manager بیایند.
bash ops/init-local-secrets.sh
docker compose up --build -d
```

در توسعه، سپس `http://localhost:8080/install` را باز کنید. Compose خودش تنظیم اتصال پایگاه‌داده و فایل‌های secret را به سرویس می‌دهد؛ wizard آن اتصال را بررسی می‌کند و secretها را در صفحه نمی‌گیرد. پس از نصب:

```bash
docker compose ps
docker compose exec app php artisan migrate:status --no-ansi
```

### Shared hosting یا PHP مستقیم

برای بستهٔ self-contained وب‌هاست، با دسترسی build این فرمان را اجرا و ZIP خروجی را استخراج کنید:

```bash
ops/package-web-release.sh 2026.12.19 /path/to/schoolyar-release.zip
```

این ZIP شامل `vendor/` و assetهای build شده است؛ برخلاف ZIP سورس، برای شروع کار نیاز ندارد ابتدا Composer یا Node روی هاست اجرا شود. فایل `.env` و داده‌های runtime در بسته نیستند. بسته را خارج از web root قرار دهید، web root دامنه را دقیقاً روی پوشهٔ `public/` تنظیم کنید، PHP را برای نوشتن `.env` و پوشه‌های runtime مجاز کنید، یک DB خالی با کاربر اختصاصی بسازید و از HTTPS به `/install` بروید. نصب‌کننده تنظیمات امن و مدیر اولیه را در چند گام می‌سازد. اگر `/install` نمایش داده نمی‌شود، اول وجود `vendor/autoload.php`، `public/build/manifest.json`، writable بودن `storage` و `bootstrap/cache` و تنظیم web root روی `public/` را بررسی کنید. در XAMPP می‌توانید release را در `htdocs/l` بگذارید و با فعال‌بودن `mod_rewrite` و `AllowOverride All` مسیر `http://localhost/l/install` را باز کنید؛ gateway امن ریشهٔ پروژه برای این حالت در بسته وجود دارد. راهنمای دقیق: `docs/INSTALLER.md`.

پس از نصب، مدیر Platform از **تنظیمات ← به‌روزرسانی نرم‌افزار** می‌تواند ZIP release را upload یا لینک مستقیم HTTPS بدهد. updater نسخه و checksumهای manifest را بررسی می‌کند، کد را backup می‌گیرد، maintenance را فعال می‌کند و migrationها را اجرا می‌کند. قبل از Apply باید backup قابل‌بازیابی DB و فایل‌های خصوصی خارج از هاست داشته باشید؛ migrationها خودکار rollback نمی‌شوند. راهنما و فرمت release: `docs/WEB_UPDATER.md`.

پیش‌نیاز lock فعلی PHP 8.4.1+ و MySQL 8.0.32+ یا MariaDB 11.4+ است. برای بسته‌سازی production-only به Composer 2 و Node.js 20.19+ یا 22.12+ روی build machine نیاز دارید؛ در هاست بعد از نصب، `ops/preflight-shared-host.sh` و راهنمای queue/scheduler را دنبال کنید. نصب‌کننده برای DB خالی است؛ updater برای انتشار نسخه‌های جدید همین پروژه است و ابزار عمومی مهاجرت schemaهای legacy ناشناخته نیست. مسیر setup را تا پایان نصب پشت محدودیت دسترسی موقت نگه دارید.

## مدل امنیت و داده

- سازمان از هدر `X-Organization-ID` حل می‌شود و عضویت فعال/بازه‌ی زمانی آن بررسی می‌شود. Platform admin از بررسی عضویت مدرسه مستثنا است.
- OTP برای والد با محدودیت نرخ، انقضا و حداکثر تلاش اجرا می‌شود. OTP پیامک در محیط production به کلید provider نیاز دارد؛ کد فقط در `APP_ENV=local` در پاسخ برگردانده می‌شود.
- فرم ثبت‌نام اطلاعات اظهارشده توسط والد را ذخیره می‌کند؛ هیچ استعلام بیرونی انجام نمی‌شود. کد ملی و داده‌های سلامت/بیمه/حمایت با cast رمزنگاری Laravel ذخیره می‌شوند و برای جستجو HMAC جداگانه دارند.
- اطلاعات سلامت، حمایت و بیمه از serialization عادی پرونده پنهان است. مسیر حساس برای مدیر سازمان/مدرسه یا دارنده‌ی مجوز صریح `student.sensitive.read`/`student.sensitive.review` باز است؛ معلم به‌طور پیش‌فرض دسترسی ندارد و هر مشاهده audit می‌شود. داده‌ی فوت والد نیز در خروجی عمومی پنهان است.
- ثبت‌نام، فهرست والد دوم و قیم را می‌پذیرد. حساب والد دوم فقط پس از OTP روی شماره‌ی اظهارشده و claim صریح به پرونده متصل می‌شود. فعال‌نشدن ربات والد دوم مانع فرایند نیست.
- پس از تأیید مدیر، حساب والدِ درخواست‌کننده و دانش‌آموز فعال می‌شوند. والد برای ادامه‌ی استفاده باید ربات مدرسه را برای دست‌کم یکی از والدین متصل کند. دانش‌آموز حساب مستقل دارد و اتصال ربات دانش‌آموز جداگانه است. شماره‌ی موبایل دانش‌آموز اجباری نیست.
- نقش‌های سازمانی در `App\Services\OrganizationRoleCatalog` و کلیدهای مجوز در `App\Services\PermissionCatalog` allowlist شده‌اند؛ `platform_admin` نقش عضویت tenant نیست و فقط فلگ سراسری کاربر است؛ مقدار هر مجوز فقط boolean است. فیلد scope غیرخالی فعلاً رد می‌شود چون محدودسازی scope در endpointها هنوز پیاده نشده است.
- رمز جدید موقت فقط در پاسخ یک‌باره‌ی reset نمایش داده می‌شود؛ رمز قبلی/OTP قابل بازیابی یا افشا نیست. کاربر در ورود بعدی ملزم به تغییر رمز است.
- callback پرداخت فقط پس از verify سمت سرور پذیرفته می‌شود. کلیدها در ستون credentials رمز‌شده و سمت سرور هستند. مبلغ همه‌جا عدد صحیح ریال است.
- audit trail خودکار prune نمی‌شود. دسترسی دیتابیس، backup و retention را مطابق سیاست مدرسه کنترل کنید. برای بررسی زنجیره‌ی hash ثبت‌شده اجرا کنید: `php artisan audit:verify-chain` یا با محدودکردن سازمان `php artisan audit:verify-chain --organization='<ULID سازمان>'`. این کنترل tamper-evident در سطح برنامه است و دستکاری هماهنگ DB/hash توسط دارنده‌ی دسترسی مستقیم را خنثی نمی‌کند؛ فرمان در آخرین اجرای کامل PHP ثبت‌شده قابل اجرا بوده، اما اجرای MariaDB/production و صحت پیکربندی استقرار همچنان تأیید نشده است.

## اتصال ارائه‌دهندگان

مدیر سازمان از مسیرهای `PUT /api/admin/integrations/{provider}` تنظیمات رمزگذاری‌شده را ثبت می‌کند. مقدار `{provider}` یکی از این‌هاست:

- `payment_zibal`، `payment_zarinpal`
- `sms_kavenegar`، `sms_melipayamak`
- `bot_telegram`، `bot_bale`، `bot_eitaa`، `bot_rubika`

تنظیم کلید API فقط یک بخش کار است: حساب فعال provider، merchant، الگوی خدماتی OTP/پیامک تأییدشده، template کاوه‌نگار/شناسه‌ی pattern ملی‌پیامک، دامنه‌ی callback و ثبت webhook پلتفرم نیز باید بیرون از برنامه انجام شود. secretهای provider را داخل git، issue، query string یا log ننویسید. قبل از فعال‌سازی تجاری، sandbox و روش امضای webhook هر provider را مطابق مستندات رسمی همان سرویس verify کنید.

قواعد اعلان در `PUT /api/admin/notification-rules` بر اساس `event_key` و `audience`، channelهای `in_app`, `bot`, `sms`، fallback و زمان ارسال کنترل می‌شوند. برای پیامک تأیید ثبت‌نام، قاعده‌ی `registration.approved` با audience `guardian` و channel پیامک را تنظیم کنید. بدون قاعده، فقط اعلان درون‌برنامه‌ای ایجاد می‌شود. fallback پیامک فقط در صورت فعال‌بودن `sms_fallback` قاعده انجام می‌شود. `immediate=false` ارسال بیرونی را به مدت `defer_minutes` (۱ تا ۱۴۴۰ دقیقه) در صف تأخیری قرار می‌دهد؛ اعلان درون‌برنامه‌ای همچنان فوری ثبت می‌شود. این قابلیت به queue driver غیرهمزمان مانند Redis نیاز دارد؛ queue همگام ممکن است تأخیر را رعایت نکند.

## APIهای اصلی

تمام مسیرها زیر پیشوند `/api` هستند. مسیرهای داخل گروه امن نیازمند `Authorization: Bearer …` و `X-Organization-ID: <ULID>`؛ اگر کاربر در همان سازمان چند نقش دارد، `X-Organization-Role: <role_key>` هم لازم است هستند، مگر آن‌که گفته شود عمومی‌اند.

| حوزه | مسیرهای کلیدی |
|---|---|
| مدیریت سامانه | `GET /platform/organizations?q=...&status=...&page=...`، `GET /platform/users?q=...` (جست‌وجوی حساب‌های فعال برای انتخاب مدیر اولیه؛ فقط `id/name/email`)، `POST /platform/organizations`، `PATCH /platform/organizations/{organization}`؛ همه فقط برای مدیر سامانه و خارج از tenant context |
| ورود/OTP | `POST /auth/login`، `POST /auth/otp/request`، `POST /auth/otp/verify`، `POST /auth/password/reset` با OTP تأییدشده (ابطال نشست‌های قبلی)، `POST /auth/guardian/claim` |
| پرونده و تأیید | `POST /registrations/family` (عمومی با OTP تأییدشده)، `GET /admin/registrations`، `POST /admin/registrations/{family}/approve|reject`، `GET /family/registration`، `PUT /family/registration/{family}` برای اصلاح و ارسال دوباره‌ی پرونده‌ی برگشتی (فقط والد ثبت‌کننده)، `GET /students`، `GET /students/{student}` |
| ربات | `POST /bots/link`، `POST /bots/webhook/{organizationId}/{platform}` (عمومی، با secret header) |
| تقویم | `GET /calendar?from=YYYY-MM-DD&to=YYYY-MM-DD` (حداکثر ۹۰ روز، فقط رویدادهای مجاز در tenant فعال) |
| اعلان | `GET /notifications`، `POST /notifications/{notification}/read`، `GET /admin/notification-settings`، `PUT /admin/notification-rules` |
| دوره و محتوا | `GET/POST /courses`، `GET/PATCH/DELETE /courses/{course}`، `GET /courses/{course}/revisions` و `POST /courses/{course}/revisions/{revision}/restore` (فقط مدیر مجاز؛ بازگردانی با ثبت snapshot جدید و حفظ progress)، `GET /courses/{course}/analytics` (پیشرفت و نمره‌ی کلی بر مبنای امتیاز تکلیف‌های منتشرشده)، `POST/DELETE /courses/{course}/lessons/{lesson}/attachments[/{attachment}]` (بارگذاری/حذف private، مدیر مجاز دوره؛ دریافت از `/attachments/{id}` با کنترل دسترسی)، `POST /courses/{course}/publish`، `POST /courses/{course}/enrollments`، `POST/PATCH/DELETE /courses/{course}/lessons[/{lesson}]`، `POST /courses/{course}/lessons/{lesson}/progress`، `GET/POST /courses/{course}/assignments`، `PATCH/DELETE /courses/{course}/assignments/{assignment}`، `POST /courses/{course}/assignments/{assignment}/publish`، `GET /courses/{course}/assignments/{assignment}/submissions`، `POST /assignments/{assignment}/submit`، `POST /assignment-submissions/{submission}/grade` |
| اعضا و نقش‌ها | `GET/POST /admin/memberships`، `PATCH /admin/memberships/{membership}` |
| یکپارچه‌سازی | `PUT /admin/integrations/{provider}` |
| پیام/گفت‌وگو | `GET/POST /conversations`، `POST /conversations/{conversation}/members`، `DELETE /conversations/{conversation}/members/{user}` (مالک گفتگو یا مدیر مجاز)، `GET /conversations/{conversation}/messages?q=عبارت` (جست‌وجوی متنی، فقط اعضا)، `POST /conversations/{conversation}/messages`، `POST /conversations/{conversation}/read`، `POST /messages/{message}/report`، `GET /admin/message-reports?status=open`، `PATCH /admin/message-reports/{report}`، ویرایش/حذف پیام و قفل مدیریتی |
| یادداشت/یادآوری | `GET/POST /notes`، `PATCH/DELETE /notes/{note}`، `GET/POST /reminders` (تکرار روزانه/هفتگی/ماهانه با سقف یک‌ساله)، `DELETE /reminders/{reminder}` (لغو کل سری)، `POST/GET /attachments` |
| اعلان مدرسه | `GET/POST /announcements`، `GET /admin/announcements`، `PATCH/DELETE /announcements/{announcement}` برای پیش‌نویس/زمان‌بندی؛ زمان‌بندی و انتشار با scheduler |
| ممیزی | `GET /admin/audit-events` و `GET /admin/audit-events/export`؛ فیلتر tenant، دسترسی مدیریتی، حذف metadata حساس و خروجی CSV محدود به ۵۰۰۰ ردیف |
| آزمون | `GET/POST /exams`، `GET/PATCH /exams/{exam}` برای خواندن/ویرایش امن پیش‌نویس متعلق به طراح (با قفل روی تلاش‌های ثبت‌شده و انتشار)، `POST /exams/import/preview` و `POST /exams/import` (XLSX)، `POST /exams/{exam}/publish`، `POST /exams/{exam}/attempts`، `POST /exam-attempts/{attempt}/navigate`، `PUT /exam-attempts/{attempt}/answers`، `POST /exam-attempts/{attempt}/submit`، `GET /my/exam-attempts` برای سوابق شخصی دانش‌آموز، `GET /my/guardian-exam-attempts` برای تلاش‌های فرزندان در خانواده‌ی تأییدشده، `GET /exam-attempts/{attempt}` برای جزئیات نتیجه‌ی مالک تلاش یا سرپرست زنده‌ی همان خانواده، نتایج و نمره‌دهی دستی. تاریخچه و جزئیات فقط با شناسه‌ی دانش‌آموز فعالِ همان tenant resolve می‌شوند؛ کلید پاسخ تنها پس از تصحیح و در صورت اجازه‌ی همان آزمون برمی‌گردد. سیاست‌های ناوبری در هر آزمون ذخیره و سمت سرور اعمال می‌شوند. |
| پرونده‌ی حساس | `GET /admin/students/{student}/sensitive-profile` (مدیر/معلم مجاز) |
| مالی | `GET /admin/payments` (مدیر مالی)، `GET/POST /invoices`، `GET /invoices/{invoice}`، `POST /payments/invoices/{invoice}/checkout`، `GET /payments/{payment}/status`، callback عمومی در `/payments/{provider}/{payment}/callback`، تطبیق مجدد مدیر با `POST /admin/payments/{payment}/reconcile` |
| رمز | `POST /auth/change-password`، `POST /admin/users/{user}/reset-password`، `POST /students/{student}/reset-password` |

برای checkout، هدر `Idempotency-Key` با مقدار یکتا و حداقل ۱۲ کاراکتر بفرستید. مقدار `provider` یکی از `zibal` یا `zarinpal` است. پس از callback، کلاینت باید وضعیت پرداخت/صورتحساب را از API بگیرد؛ برگشت مرورگر به‌تنهایی تأیید مالی نیست.

## عملیات Production

- TLS را در load balancer/reverse proxy جلویی فعال کنید؛ فقط `APP_URL=https://…` تنظیم شود، `APP_DEBUG=false` باشد و کوکی session با `SESSION_SECURE_COOKIE=true` ارسال شود.
- `.env` و کلید APP_KEY را از secret manager تزریق کنید و در image، git، backup بدون رمزگذاری یا log قرار ندهید. تغییر APP_KEY بدون برنامه‌ی چرخش باعث غیرقابل‌خواندن‌شدن اطلاعات encrypted فعلی می‌شود.
- MariaDB و Redis در Compose port عمومی ندارند؛ آن‌ها را روی شبکه‌ی خصوصی نگه دارید. Redis persistence و حجم‌های MariaDB/فایل خصوصی باید خارج از میزبان هم backup شوند.
- از دیتابیس، volumeهای `private_storage` و `font_storage` backup رمزگذاری‌شده بگیرید؛ `ops/backup.sh` و `ops/backup-shared-host.sh` هر سه را رمزگذاری و checksum می‌کنند. restore را دوره‌ای در محیط جدا تمرین کنید. backup و restore باید با همان نسخه‌ی schema و کلید رمزنگاری هماهنگ باشند.
- logها را به سامانه‌ی مرکزی با دسترسی محدود بفرستید؛ credential، OTP، کد ملی و محتوای سلامت را log نکنید. پیش از انتشار نسخه، queue lag، صف failed، پاسخ providerها و خطای callback را پایش کنید.
- `storage/app/private` عمداً private است. فایل‌ها فقط از API مجاز و پس از بررسی عضویت گفتگو دانلود می‌شوند؛ مسیر filesystem را مستقیماً به Nginx ارائه نکنید.

## گام‌های اعتبارسنجی پیش از Production

1. اجرای `composer install`, `php artisan migrate:fresh` در محیط staging و بررسی همه‌ی migrationها روی همان MariaDB نسخه‌ی production.
2. اجرای `php artisan test` و افزودن تست‌های integration برای OTP، مجوز دسترسی tenant، عزل داده‌ی سلامت، تأیید ثبت‌نام، callbackهای پرداخت و retry صف.
3. آزمون sandbox واقعی Zibal/Zarinpal؛ شامل callback تکراری، لغوشده، مبلغ/authority نادرست، timeout شبکه، برگشت خطای provider و پرداخت جزئی.
4. آزمون providerهای SMS و ربات با حساب sandbox/آزمایشی و ثبت webhook واقعی با secret اختصاصی؛ payload نمونه‌ی هر platform را بررسی کنید.
5. بازبینی امنیتی، rate limiting، CORS/CSRF، storage خصوصی، backup رمزگذاری‌شده/restore drill، log redaction و retention، و آزمون بار صف.
6. تنظیم ruleهای اعلان سازمان به‌صورت شفاف و اخذ رضایت/اطلاع‌رسانی لازم برای SMS و پیام‌رسان‌ها.
7. رابط React اکنون ورود/OTP، انتخاب tenant/نقش و بخش‌های اصلی را به API متصل می‌کند؛ بااین‌حال ویرایش پرونده/گفتگو، تجربه‌ی کامل دسترس‌پذیری، تست مرورگر و پوشش همه‌ی گردش‌کارها همچنان نیازمند بازبینی و تکمیل است. ماتریس وضعیت را در `IMPLEMENTATION_AUDIT.md` ببینید.

## ساختار مهم

- `app/Http/Controllers/Api` مسیرهای HTTP
- `app/Services/Billing` adapterهای Zibal و Zarinpal
- `app/Http/Controllers/Api/CourseController.php` و `app/Models/Course*` مدیریت محتوای آموزشی و پیشرفت
- `resources/js/ExamComposer.tsx`، `resources/js/CourseComposer.tsx`، `resources/js/CourseAssignments.tsx` و `resources/js/AuditEvents.tsx` ویرایشگرهای آزمون/دوره/تکلیف و گزارش ممیزی در UI
- `app/Services/Notifications` SMS، ربات و dispatcher
- `app/Console/Commands` انتشار اعلان و ارسال یادآوری‌های زمان‌بندی‌شده
- `database/migrations` schema اصلی و OTP/link/reset audits
- `resources/js/PlatformOrganizationManagement.tsx` مدیریت سازمان‌های مدیر سامانه، جست‌وجوی امن مدیر اولیه و وضعیت tenant
- `resources/js` رابط React موجود
- `docker-compose.yml`, `Dockerfile`, `Dockerfile.nginx`, `docker/nginx.conf` استقرار کانتینری

## کنترل ناوبری، نمایش ریاضی و درون‌ریزی آزمون

- طراح در فرم ساخت آزمون می‌تواند مستقل تنظیم کند: بازگشت به سؤال قبلی، فهرست سؤال‌ها و پرش، مرور پیش از ثبت نهایی، عبور از سؤال بی‌پاسخ، اصلاح پاسخ ذخیره‌شده، ترتیب تصادفی سؤال/گزینه و نمایش کلید پاسخ پس از تصحیح.
- این سیاست‌ها فقط مخفی‌سازی دکمه در React نیستند: API دسترسی به سؤال جاری را کنترل می‌کند، پاسخ سؤال غیرجاری را رد می‌کند، جابه‌جایی را زیر قفل تلاش ثبت می‌کند و نمره/کلید پاسخ را در payload حین آزمون نمی‌فرستد. تنظیمات ناوبری در baseline فعلی `database/migrations/create_lms_schema.php` ثبت شده‌اند.
- متن سؤال/گزینه می‌تواند شامل TeX با delimiterهای `\\( ... \\)` برای فرمول درون‌خطی و `\\[ ... \\]` برای فرمول جدا باشد. KaTeX با `trust: false` آن را render می‌کند؛ HTML خام و فرمول spreadsheet اجرا نمی‌شوند.
- ویرایشگر STEM ابزار درج فرمول، مدل‌های حجم/اجسام هندسی، اتم و لایه‌های ظرفیت، مدل‌های شماتیک پیوند، بردار، نمودار و مدار دارد. سؤال عددی پاسخ‌کلید، tolerance و واحدهای پذیرفته‌شده می‌گیرد و ارقام فارسی و نماد علمی را تصحیح می‌کند؛ تبدیل واحد خودکار انجام نمی‌شود. برای راهنمای دقیق و محدودیت علمی شکل‌ها، `docs/EXAM_STEM_AUTHORING.md` را ببینید.
- دسته‌بندی آزمون می‌تواند درس، پایه، رشته/شاخه، کد کتاب و سال ویرایش را نگه دارد؛ فصل و مبحث نیز در سطح سؤال ثبت می‌شوند. محتوای کتاب‌های رسمی به‌صورت bulk وارد نشده است؛ این فیلدها برای ارجاع نسخه و ساخت محتوای مجاز طراح‌اند. migration افزایشی `2026_12_18_000001_add_exam_subject_alignment_fields.php` باید اجرا شود.
- فرم نمونه‌ی Excel در `public/templates/exam-import-template.xlsx` (و منبع آن در `resources/templates/`) است. برگه‌ی `Settings` تنظیمات و سیاست‌ها، `Questions` سطرهای قابل ورود، `Examples` مثال آموزشی و `Instructions` راهنما را دارد. در UI ابتدا Preview سمت سرور، سپس تأیید طراح و ایجاد پیش‌نویس انجام می‌شود.
- import فقط `.xlsx` تا ۵ مگابایت و حداکثر ۲۰۰ سؤال را می‌پذیرد؛ سرستون‌ها/type/نمره/کلید پاسخ/گزینه‌ها اعتبارسنجی می‌شوند و هر سلول Formula از نوع Excel رد می‌شود. پاسخ صحیح/توضیح فقط در preview مجاز طراح و بعد از تصحیح طبق تنظیم آزمون ارائه می‌شود.
- وابستگی PHP `phpoffice/phpspreadsheet` در `composer.json` و extension مربوط به GD/Zip در image Docker افزوده شده است؛ `composer.lock` در workspace موجود است. در محیط پشتیبانی‌شده `composer install` را اجرا و سازگاری lock با نسخه‌ی PHP و extensionهای استقرار را بررسی کنید؛ در صورت تغییر وابستگی‌ها، lock را آگاهانه به‌روزرسانی کنید.

## وضعیت آزمون و حدود اعتبارسنجی

در آخرین اجرای کامل، PHPUnit **۲۴۷ تست / ۳۶۷۲ assertion**، PHP lint روی **۲۲۱ فایل** و `bash -n` روی **۱۱ اسکریپت** موفق شدند؛ `npm run typecheck`، `npm run build` و **۵ آزمون E2E مرورگری** نیز موفق بودند. `npm audit` آسیب‌پذیری گزارش نکرد. آزمون‌ها روی SQLite هستند و MariaDB/Redis، provider sandbox/واقعی و deployment production در این workspace تأیید نشده‌اند. برای ریزشواهد و تعریف دقیق درصدها، `PROGRESS_STATUS.md` را ببینید؛ درصد تکمیل کل محصول فعلاً N/A است، چون backlog وزن‌دار و معیار پذیرش کامل تعریف نشده است.
