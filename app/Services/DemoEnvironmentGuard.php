<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class DemoEnvironmentGuard
{
    public function assertDemoDatabase(): void
    {
        if (! config('demo.enabled')) {
            throw new RuntimeException('DEMO_MODE=true باید توسط میزبان فعال شده باشد؛ دمو در نصب عادی خاموش است.');
        }
        if (! Schema::hasTable('lms_installations') || ! DB::table('lms_installations')->exists()) {
            throw new RuntimeException('ابتدا نصب اصلی را کامل کنید؛ درون‌ریزی دمو فقط روی برنامهٔ نصب‌شده مجاز است.');
        }

        $slug = (string) config('demo.organization_slug');
        $organization = Organization::withTrashed()->where('slug', $slug)->first();
        if ($organization) {
            $settings = is_array($organization->settings) ? $organization->settings : [];
            if (($settings['demo_fixture_version'] ?? null) !== 1 || ($settings['demo'] ?? false) !== true) {
                throw new RuntimeException('شناسهٔ سازمان دمو متعلق به سازمان دیگری است یا نشانگر دادهٔ دمو معتبر نیست؛ هیچ تغییری اعمال نشد.');
            }

            return;
        }

        $hasher = app(IdentityHasher::class);
        foreach (config('demo.accounts', []) as $account) {
            $hash = $hasher->hash((string) $account['id']);
            if (User::query()->where('national_id_hash', $hash)->exists()) {
                throw new RuntimeException('یکی از شناسه‌های رزروشدهٔ دمو از قبل به کاربر دیگری تعلق دارد؛ درون‌ریزی برای جلوگیری از تداخل متوقف شد.');
            }
        }
    }
}
