# Build تکرارپذیر، نصب/ارتقا و بازیابی

## وضعیت واقعی این تحویل

این تغییرات قرارداد تولید artifact را deterministic کرده‌اند: ZIP entryها مرتب و دارای timestamp ثابت از `SOURCE_DATE_EPOCH` هستند؛ اگر متغیر تنظیم نشود، timestamp ثابت DOS/ZIP (`1980-01-01 UTC`) فقط برای metadata فایل ZIP به کار می‌رود و فیلد زمان ساخت در manifest درج نمی‌شود؛ CI مقدار آن را از commit فعلی می‌گیرد. dependencyها باید فقط از `composer.lock` و `package-lock.json` با `composer install` و `npm ci` نصب شوند. CI برای دو بستهٔ پیاپی از سورس و build یکسان، SHA-256 برابر را بررسی می‌کند.

این تضمین فقط برای یک toolchain/build ورودی ثابت است؛ برابری بین نسخه‌های متفاوت PHP/Composer/Node/Python یا سیستم‌عامل بدون pin کردن image دقیق ادعا نمی‌شود. شماره `madreseyar-v1.0.0` نام نسخهٔ محصول است، نه approval یا آمادگی production.

## حداقل runtime اعلام‌شده در installer

- PHP حداقل نسخهٔ مستندشده در `docs/INSTALLER.md` (در حال حاضر PHP 8.4.1+) و extensionهای preflight؛ Sodium باید در همان PHP/FPM/Apache مورد استفاده فعال باشد.
- دیتابیس نصب تازه: MySQL 8.0.32+ یا MariaDB 11.4+؛ SQLite فقط تست/local.
- وابستگی‌های composer با constraint و lockfile؛ build release در CI باید `composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader` را انجام دهد. اگر Composer در build environment حاضر نیست، بستهٔ local `vendor/` فقط با هش ثبت می‌شود و نباید به‌عنوان vendor production-only معرفی شود.
- PHP/Sodium/DB نسخهٔ محیط نصب باید از preflight ثبت شود؛ hash manifest جایگزین health probe runtime نیست.

## CI ایزوله

Workflow فعلی SQLite/full PHP، MariaDB 11.4 fresh/legacy-upgrade/rollback و suite، Redis 7 queue/cache/session smoke را پوشش می‌دهد. هیچ jobی به دیتابیس production وصل نمی‌شود. برای پذیرش release باید jobهای جاری سبز باشند، artifact دوبار reproducible باشد و installer/browser acceptance در imageهای پشتیبانی‌شده افزوده/سبز شود. این CI به‌تنهایی XAMPP دستگاه کاربر، provider واقعی، restore production یا پذیرش مدرسه را اثبات نمی‌کند.

## Probe وب XAMPP (دستی، فقط loopback)

1. XAMPP را روی دستگاه هدف روشن کنید و مطمئن شوید Apache از همان PHP directory که قرار است برنامه را اجرا کند استفاده می‌کند.
2. `ops/xampp-web-runtime-probe.php` را موقتاً به ریشهٔ `public/` برنامه کپی کنید.
3. فقط از همان دستگاه به `http://127.0.0.1/<base-path>/xampp-web-runtime-probe.php` بروید. اسکریپت هر remote address غیر-loopback را با 404 رد می‌کند و فقط SAPI، نسخه PHP، وضعیت Sodium و نام تابع‌های رمزنگاری لازم را گزارش می‌کند؛ `phpinfo()`، environment، path و secret چاپ نمی‌شود.
4. خروجی را به‌عنوان شاهد محیط محلی ثبت کنید؛ پس از ثبت، فایل کپی‌شده را حذف کنید و حذف آن را از `public/` تأیید کنید. نسخهٔ committed در `ops/` قابل اجرا از web root نیست مگر دستی کپی شود.
5. بعد از آن، سازگاری DB/queue/storage را در CI یا staging ایزوله بسنجید. هرگز credential یا دیتابیس production را در probe/CI وارد نکنید.

## Runbook محافظه‌کارانهٔ backup/restore/rollback

این runbook نمونهٔ عملیاتی است؛ نام DB، کاربر و مسیرها را اپراتور از environment امن تعیین می‌کند. فرمان‌ها را روی production اجرا نکنید مگر change approval/backup window و مسئول DBA حاضر باشند.

1. **پیش از تغییر:** maintenance/queue policy را طبق محیط اعلام کنید؛ snapshot مستقل دیتابیس و نسخهٔ رمزگذاری‌شدهٔ `.env`/کلیدها و private uploads بگیرید. checksum، زمان، حجم، engine/version و encryption key custody را خارج از همان host ثبت کنید. بکاپی که هنوز restore نشده، قابل اتکا فرض نشود.
2. **بازیابی آزمایشی:** در شبکهٔ جدا و DB خالی، restore را انجام دهید؛ `migrate:status`, schema/table counts, row-counts منتخب بدون PII، فایل‌های خصوصی/permission، login و audit-chain را verify کنید. هرگز restore را روی دیتابیس اصلی overwrite نکنید.
3. **Release install:** artifact دارای manifest/hash و build id را بررسی کنید. نصب fresh فقط روی DB خالی پشتیبانی‌شده انجام شود؛ installer browser مسیر upgrade DB موجود نیست.
4. **Upgrade:** فقط از مبدأیی که نسخه و migration lineage آن در fixture/CI مشخصاً آزموده شده است. پیش از اجرای migration، clone/staging آزموده و DBA تأیید دهد. migration ناشناخته/جزئی را reset یا `migrate:fresh` نکنید.
5. **Rollback کد:** اگر migration هنوز اجرا نشده، به artifact قبلی hash-verified برگردید و health check کنید. اگر migration داده/ساختار را تغییر داده، صرفاً کد را عقب‌گرداندن کافی/ایمن نیست؛ مسیر بازیابی DB و private files از snapshot تأییدشده را در staging تمرین کنید. migration rollback تنها وقتی مجاز است که مشخصاً reversible و در CI ثابت شده باشد.
6. **پس از بازیابی:** queue را کنترل‌شده راه بیندازید، private-storage access، fonts و timestamp/timezone را verify کنید، سپس maintenance را بردارید. نتیجه و زمان/مسئول را ثبت کنید.

## معیار release gate

- status همهٔ workflowهای CI و reproducibility برابر pass؛ هر build دوباره روی همان commit/environment hash یکسان داشته باشد.
- manifest شامل نسخهٔ `madreseyar-v...` و SHA-256 فایل‌ها باشد؛ archive با `.env`, `public/hot`, DB dump یا user uploads رد شود.
- نصب fresh و upgrade هر source lineage پشتیبانی‌شده در CI ایزوله انجام شده باشد.
- backup restore و rollback/recovery در clone/staging اجرا و evidence ثبت شده باشد.
- XAMPP web-SAPI probe از خود Apache/PHP مقصد ثبت شده باشد؛ CLI `php -m` جایگزین نیست.
- محصول/داده/route/delete cascade sign-offهای مدرسه تکمیل باشد. Gate ناقص یعنی عدم مجوز production.
