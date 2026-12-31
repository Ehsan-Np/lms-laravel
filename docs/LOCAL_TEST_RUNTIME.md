# محیط تست محلی کم‌مصرف

## انتخاب فنی

برای E2E و PHPUnit این پروژه به سرور MariaDB/Redis جداگانه نیاز ندارد: `phpunit.xml` از SQLite حافظه‌ای استفاده می‌کند و Playwright یک SQLite فایل‌محور موقت در پوشهٔ سیستم (`/tmp`) می‌سازد، migration را اجرا می‌کند و در پایان پاک می‌کند. این روش حجم دیتابیس دائمی را صفر می‌کند، نصب سرویس/daemon و credential نمی‌خواهد و به production وصل نمی‌شود. به‌دلیل تک‌worker بودن Playwright، PHP built-in server نیز با یک worker اجرا می‌شود تا حافظه کمتر مصرف شود و احتمال قفل SQLite پایین بماند.

PHP کاربرمحور و ثابت‌شده با checksum در `~/.local/opt/schoolyar-test-runtime` نصب می‌شود؛ Composer نیز کنار آن است. نصب apt/sudo و تغییر در فایل‌های سیستم انجام نمی‌شود.

## نصب/بازسازی runtime

```sh
cd /home/user/lms-laravel
bash ops/setup-local-test-runtime.sh
export PATH="$HOME/.local/bin:$PATH"
```

نسخه‌ها در اسکریپت pin و checksum می‌شوند. runtime دارای PHP 8.4، PDO SQLite/MySQL، Sodium، mbstring، XML و XMLReader/XMLWriter، ZIP، cURL، GD، Intl و OpenSSL است؛ PDO MySQL برای بررسی وابستگی Composer و MariaDB-config نیز حاضر است، هرچند خود تست‌های سریع از SQLite استفاده می‌کنند. در Playwright، PHP محلی به‌صورت خودکار انتخاب می‌شود؛ در صورت نیاز می‌توان `PHP_BIN=/path/to/php` داد.

## اجرای بررسی‌ها

```sh
export PATH="$HOME/.local/bin:$PATH"
composer validate --strict
composer check-platform-reqs
php artisan test
npm run test:e2e
```

E2E از SQLite موقت جدا از داده‌های پروژه استفاده می‌کند و `globalSetup` آن را با `migrate:fresh` می‌سازد و seed تست را اجرا می‌کند. هیچ `.env` واقعی یا دیتابیس production را استفاده نکنید.

## اجرای تأییدشده در این checkpoint

- `composer validate --strict` و `composer check-platform-reqs`: موفق؛ PHP 8.4.29 و نیازمندی‌های نصب‌شده با lock/vendor تطبیق داشتند.
- `php artisan migrate:fresh --force` روی SQLite فایل موقت: هر 5 migration موفق شدند.
- `vendor/bin/phpunit --no-progress`: موفق؛ **346 تست، 5843 assertion**، حدود 3:02، اوج حافظهٔ اعلام‌شده 109 MB.
- `npm run test:e2e`: موفق؛ **10/10** تست Playwright، شامل مسیر موبایل و axe WCAG 2.1 AA در checkpoint کنونی؛ حدود 2:24 با یک worker.
- `npm run typecheck`, `npm run build` (70 ماژول)، `npm run check:time-format` (246 source file / 3 locale) و PHP lint (327 فایل): موفق.
- `php artisan test` نیز exit code صفر داد، اما خروجی command wrapper 336 مورد را WARN علامت زد؛ اجرای مستقیم PHPUnit بالا را برای شمارش تست/assertion ثبت کرده‌ام. Warnings wrapper را نباید معادل assertion failure تلقی یا از گزارش پنهان کرد.

در این ماشین ظرفیت اولیهٔ مشاهده‌شده حدود 19 GiB فضای آزاد در filesystem ریشه و 19 GiB در home بود؛ حافظهٔ در دسترس حدود 1.2 GiB بود. binary ثابت PHP پس از استخراج حدود 90 MB است، Composer حدود 4 MB و SQLite موقت؛ MariaDB server برای مجموعهٔ سریع فعلی RAM/فضای اضافی می‌گرفت و لازم نبود. فایل‌های دانلودی موقت در `/tmp` بعد از setup پاک می‌شوند.

برای حذف فقط دیتابیس‌های موقت E2E:

```sh
rm -f "$(python3 -c 'import tempfile,os; print(os.path.join(tempfile.gettempdir(), "schoolyar-playwright-e2e.sqlite"))')"*
```

این محیط lightweight برای اجرای تست‌های موجود و migrationهاست؛ تست MariaDB-specific (`phpunit.mariadb.xml`) نیازمند MariaDB server جداگانه یا service در CI است و نباید با SQLite به‌عنوان معادل قطعی SQL dialect/locking/production پذیرفته شود.
