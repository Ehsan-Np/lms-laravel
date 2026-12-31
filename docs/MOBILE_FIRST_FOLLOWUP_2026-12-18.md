# پیگیری Mobile-first

**دامنهٔ این checkpoint:** shell عمومی React و قواعد responsive سراسری به‌علاوهٔ تست مرورگر؛ این گزارش پذیرش نهایی تک‌تک دستگاه‌ها/صفحات نیست.

## پیاده‌سازی

- `resources/js/App.tsx`: نوار پایینی میانبرهای موبایل و sheet اسکرول‌پذیر «همهٔ بخش‌ها» با صفحات مجاز نقش؛ وضعیت صفحهٔ فعال، backdrop/Escape، قفل اسکرول body، بازگشت focus، focus trap با Tab/Shift+Tab و ARIA.
- `resources/js/app.css`: responsive زیر 760px و زیر 380px برای shell، فرم‌ها، کارت‌ها، gridها، wrapper جداول، modalها، آزمون، safe-area، reduced motion و فوکوس صفحه‌کلید. دکمهٔ سفارشی‌سازی روی موبایل از روی نوار پایین منتقل شد؛ حداقل کنتراست table headers/statusها/دکمهٔ disabled/متن گفتگو اصلاح شد.
- `resources/views/app.blade.php`: `viewport-fit=cover`.
- `tests/e2e/core-journeys.spec.ts`: آزمون عرض 390 و 320px برای overflow، همهٔ صفحات مجاز مدیر، sheet/focus/scroll lock، هدف لمس؛ آزمون axe WCAG 2.1 AA برای login/dashboard/forms/moderation.

## نتیجهٔ تأیید این checkpoint

- `npm run test:e2e`: **۱۰/۱۰ تست Playwright موفق**، شامل موبایل، جریان‌های اصلی نقش/ثبت‌نام/نمره/پیام/پرداخت، و axe WCAG 2.1 AA. اجرای نهایی حدود 2.4 دقیقه و یک worker.
- `npm run typecheck` و `npm run build` موفق؛ Vite 7.3.8، 70 ماژول.
- E2E با PHP 8.4.29 و SQLite فایل‌محور موقت اجرا شد؛ خطای اولیهٔ نبود PHP رفع شد. در نخستین اجرای runtime، تست موبایل برخورد FAB سفارشی‌سازی با bottom nav را کشف کرد و برطرف شد؛ اجرای بعدی pass شد. آزمون axe نیز چند رنگ با کنتراست زیر 4.5:1 را یافت که اصلاح و دوباره pass شدند.
- گزارش/ویدئوهای موقت پس از ثبت نتیجه از workspace پاک شدند.

## محدودیت و پذیرش باقی‌مانده

- همهٔ صفحات lazy-loaded در 320px توسط تست موبایل به‌ترتیب باز شدند و overflow سند بررسی شد، اما رفتار همهٔ حالت‌های بارگذاری/خطا، landscape، تبلت، zoom، keyboard مجازی و اسکرول داخلی تک‌تک فرم‌ها/جدول‌ها مرور جامع چشمی نشده است.
- آزمون Chromium headless است؛ iOS Safari و Android Chrome واقعی، screen reader، reduced-motion عملی، Zoom و acceptance/sign-off مدرسه هنوز اجرا نشده‌اند.
- axe در چند مسیر مشخص، pass است؛ این معادل ممیزی accessibility کل برنامه نیست. ادعای «۱۰۰٪ بدون مشکل» قابل اثبات نیست تا دامنهٔ تست دستگاهی و sign-off تکمیل شود.

## گام بعدی

1. مرور دستگاهی iOS Safari و Android Chrome در 320/360/390px و tablet؛ landscape، virtual keyboard، safe-area و scrolling.
2. تست دستی مسیرهای تمام نقش‌ها و حالات empty/loading/error، جدول‌های پیمایشی، modalهای طولانی و انتخاب فایل/عکس.
3. ثبت دستگاه/مرورگر/سناریو/نتیجه/موارد باز و sign-off مالک محصول/مدرسه؛ سپس پذیرش نسخه‌ای، نه ادعای بی‌نقصی مطلق.
