# علت‌یابی Sodium و پوشش فونت در سراسر برنامه

## تصحیح مهم

نسخهٔ `.07` که در پاسخ قبلی ارائه شد، Sodium را اشتباهاً از پیش‌نیاز اجباری حذف می‌کرد. کاربر چنین تغییری نخواسته بود. **از `.07` استفاده نکنید.** در نسخهٔ `.08` Sodium دوباره پیش‌نیاز اجباری شد؛ بستهٔ `.09` همان رفتار را همراه با مستندات دقیق‌تر داشت. بستهٔ محصول `madreseyar-v1.0.0` هم این الزام را حفظ می‌کند و با smoke تازه بررسی شده است؛ اصلاح فونت سراسری و مسیرهای نصب زیرشاخه‌ای نیز حفظ شده‌اند.

## تشخیص از روی لاگ XAMPP

این پیام به‌تنهایی نشان نمی‌دهد برنامه «تشخیص» را اشتباه انجام می‌دهد؛ پیام PHP می‌گوید افزونه در PHPیی که Apache اجرا کرده، با موفقیت بارگذاری نشده است، پس `extension_loaded('sodium')` طبیعی است که `false` شود و نصب‌کننده آن را مفقود گزارش کند.

در لاگ ارسالی این روند دیده می‌شود:

- در آغاز: PHP نتوانسته `sodium`/`php_sodium.dll` را در `C:\xampp\php\ext` پیدا کند (`The specified module could not be found`).
- در اجرای بعدی: خطا به `The specified procedure could not be found` تغییر کرده است. این نشانه معمولاً یعنی DLL پیدا شده ولی با PHP/ABI فعلی سازگار نیست یا وابستگی/تابع مورد انتظار را ندارد.
- همان لاگ هر دو نام `sodium` و `php_sodium.dll` را امتحان می‌کند و برای نام دوم fallback عجیب `php_php_sodium.dll.dll` را هم نشان می‌دهد؛ بنابراین احتمال چند directive متفاوت یا DLL ناسازگار وجود دارد.
- Apache همان‌جا PHP `8.6.1` x64 را گزارش می‌کند. DLL باید از **همان بسته و همان build دقیق XAMPP/PHP** باشد؛ DLL مربوط به نسخه یا build دیگری را نباید کپی کرد.
- `Module "openssl" is already loaded` یک هشدار جداست و از بارگذاری تکراری OpenSSL می‌آید. هشدار SSL برای `www.example.com` نیز به Sodium ربطی ندارد.

از لاگ موجود نمی‌شود با قطعیت گفت فایل DLL فعلاً غایب است یا DLL ناسازگار/وابستگی کم دارد؛ برای تفکیک نهایی باید مسیر php.ini فعال و نتیجهٔ آزمون از خود Apache دیده شود. ولی روشن است که در زمان این لاگ، PHP وب Sodium را سالم بارگذاری نکرده بوده است.

## اصلاح پروژه

- Sodium در `InstallerService` دوباره جزو افزونه‌های لازم است و نبود آن نصب را متوقف می‌کند؛ حذفش نکرده‌ایم.
- پیام پیش‌نیاز برای Sodium توضیح می‌دهد که فعال‌کردن خط php.ini کافی نیست و Apache باید DLL را واقعاً بارگذاری کند.
- `ext-sodium: *` در `composer.json` و `composer.lock` ثبت شده تا Composer/preflight هم نیاز پروژه را بسنجد.
- regression test افزونهٔ Sodium را عمداً «بارگذاری‌نشده» شبیه‌سازی می‌کند و تأیید می‌کند پیش‌نیاز اجباری باقی می‌ماند و پیام راهنما دارد.
- پوستهٔ نصب همهٔ گام‌ها از فونت محلی Arad استفاده می‌کند؛ خود برنامه فونت انتخاب‌شدهٔ سیستم/سفارشی را حفظ می‌کند. URL فونت‌ها relative شده‌اند تا در `/m/` هم فایل‌ها پیدا شوند.

## دستور بررسی دقیق در XAMPP

1. XAMPP Control Panel → Apache → Config → PHP (`php.ini`) را باز کنید؛ این فایل مبناست، نه لزوماً `php.ini` مربوط به CLI.
2. در همان فایل فقط یک خط فعال برای Sodium داشته باشید:
   ```ini
   extension_dir="C:\xampp\php\ext"
   extension=php_sodium.dll
   ```
   خط‌های دیگرِ فعال مثل `extension=sodium` یا تکرار `extension=php_sodium.dll` را کامنت کنید. مطمئن شوید `C:\xampp\php\ext\php_sodium.dll` از همان نصب فعلی XAMPP است. DLL دیگری را دانلود/جایگزین نکنید.
3. اگر فایل DLL وجود ندارد، XAMPP/PHP همان build را Repair یا دوباره نصب کنید تا فایل خودش برگردد. اگر DLL وجود دارد ولی «specified procedure could not be found» باقی است، آن فایل با build فعلی سازگار نیست یا dependency آن جور نیست؛ reinstall/repair همان XAMPP امن‌تر از کپی DLL است.
4. برای تشخیص از **PHP وب**، موقتاً `sodium-check.php` را داخل `C:\xampp\htdocs` بسازید:
   ```php
   <?php
   header('Content-Type: text/plain; charset=utf-8');
   echo 'PHP: ', PHP_VERSION, PHP_EOL;
   echo 'Loaded ini: ', php_ini_loaded_file(), PHP_EOL;
   echo 'Scanned ini: ', php_ini_scanned_files() ?: '(none)', PHP_EOL;
   echo 'Extension dir: ', ini_get('extension_dir'), PHP_EOL;
   echo 'Sodium: ', extension_loaded('sodium') ? 'ON' : 'OFF', PHP_EOL;
   ```
   از مرورگر `http://localhost/sodium-check.php` را باز کنید. باید مسیر ini و PHP وب را ببینید و `Sodium: ON` باشد. بعد فایل آزمایشی را حذف کنید.
5. Apache را restart کنید. اگر Sodium روشن شد اما برنامه هنوز آن را مفقود می‌بیند، نسخهٔ footer نصب را بررسی کنید؛ باید `.09` باشد و OPcache/Apache را restart کرده باشید. اگر 500 باقی است، log جدید همان درخواست را بفرستید.
6. در `php.ini` فقط یک خط فعال `openssl` بگذارید تا هشدار جداگانهٔ تکراری آن رفع شود.

## Font coverage

- هر چهار صفحهٔ installer از layout مشترک دارای فونت محلی استفاده می‌کنند.
- بخش React، فرم‌ها، دکمه‌ها و چاپ گزارش از فونت سراسری و تنظیم فونت موجود استفاده می‌کنند.
- آزمون E2E فایل CSS فونت و تک‌تک فایل‌های فونت را بررسی می‌کند؛ همهٔ فایل‌ها local هستند و درخواست CDN لازم نیست.

## آزمون‌ها و بسته

- PHPUnit: **۳۳۷ تست، ۵۷۳۵ assertion، موفق**.
- Playwright Chromium: **۹/۹ journey موفق** در اجرای کامل پس از اصلاح فونت؛ تغییرهای بعدی فقط Sodium، Composer و تشخیص پیش‌نیاز بودند.
- TypeScript typecheck و Vite build موفق؛ Laravel Pint روی **۳۲۴ فایل** PASS.
- Composer `check-platform-reqs --no-dev`: موفق روی PHP لینوکسی workspace با Sodium بارگذاری‌شده.
- smoke بستهٔ `.09`، بدون `.env` و APP_KEY، با `SESSION_DRIVER=database` و DB عمداً غیرقابل‌دسترس: `/` به `/install` هدایت شد؛ `/install` و stylesheet فونت هر دو ۲۰۰ دادند.

**محدودیت شواهد:** ابزار به Apache/XAMPP ویندوز کاربر دسترسی ندارد. PHP این workspace Sodium را دارد؛ پس نمی‌توانم حالت خراب DLL کاربر را اینجا واقعاً اجرا کنم. آزمون regression حالت «extension_loaded=false» را در سرویس پیش‌نیاز شبیه‌سازی می‌کند، اما تأیید نهایی باید از probe وب و لاگ جدید همان XAMPP باشد.

- نسخه: `2026.12.26.09`
- ZIP: `schoolyar-lms-hosting-installer-2026.12.26.09.zip`
- فایل‌های checksummed: **۷۱۴۹**؛ اندازه: **۱۴٬۸۹۸٬۷۳۳ بایت**
- SHA-256: `136a09491e62ec9d07a335c6ee7b8cb5b4dd00b84b0c8576dece6ae7a60ed30c`
