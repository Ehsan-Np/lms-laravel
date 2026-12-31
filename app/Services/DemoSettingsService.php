<?php

namespace App\Services;

use App\Models\DemoSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class DemoSettingsService
{
    public function defaults(): array
    {
        $accounts = [];
        foreach (config('demo.accounts', []) as $account) {
            $role = (string) ($account['role'] ?? '');
            if ($role === '') {
                continue;
            }
            $accounts[$role] = [
                'show_username' => true,
                'show_password' => true,
            ];
        }

        return [
            'demo_enabled' => false,
            'login_panel_enabled' => true,
            'customization_enabled' => true,
            'accounts' => $accounts,
        ];
    }

    public function settings(): array
    {
        $settings = $this->mergeSettings($this->defaults(), $this->readPersistentSettings());
        try {
            $stored = DemoSetting::query()->whereIn('setting_key', array_keys($settings))->get()->keyBy('setting_key');
        } catch (\Throwable) {
            return $settings;
        }

        foreach ($settings as $key => $default) {
            $value = $stored->get($key)?->setting_value;
            if ($key === 'accounts' && is_array($value)) {
                foreach ($default as $role => $flags) {
                    $settings[$key][$role] = array_replace($flags, is_array($value[$role] ?? null) ? $value[$role] : []);
                }
            } elseif (is_bool($value)) {
                $settings[$key] = $value;
            }
        }

        return $settings;
    }

    public function update(array $input, ?string $updatedBy): array
    {
        $current = $this->settings();
        $allowedRoles = array_keys($current['accounts']);
        $accounts = $current['accounts'];
        foreach (($input['accounts'] ?? []) as $role => $flags) {
            if (! in_array($role, $allowedRoles, true) || ! is_array($flags)) {
                throw ValidationException::withMessages(['accounts' => 'نقش انتخاب‌شده برای حساب دموی معتبر نیست.']);
            }
            $accounts[$role] = [
                'show_username' => (bool) ($flags['show_username'] ?? $accounts[$role]['show_username']),
                'show_password' => (bool) ($flags['show_password'] ?? $accounts[$role]['show_password']),
            ];
        }

        $demoEnabled = array_key_exists('demo_enabled', $input) ? (bool) $input['demo_enabled'] : $current['demo_enabled'];
        if ($demoEnabled && ! config('demo.enabled')) {
            throw ValidationException::withMessages(['demo_enabled' => 'برای فعال‌سازی دمو، ابتدا DEMO_MODE را در تنظیمات میزبان فعال کنید.']);
        }
        if ($demoEnabled) {
            $raw = DB::table('organizations')->where('slug', config('demo.organization_slug'))->value('settings');
            $organizationSettings = is_array($raw) ? $raw : (is_string($raw) ? json_decode($raw, true) : null);
            if (! is_array($organizationSettings) || ($organizationSettings['demo'] ?? false) !== true || ($organizationSettings['demo_fixture_version'] ?? null) !== 1) {
                throw ValidationException::withMessages(['demo_enabled' => 'ابتدا فضای ساختگی دمو را با فرمان امن درون‌ریزی کنید.']);
            }
        }
        $next = [
            'demo_enabled' => $demoEnabled,
            'login_panel_enabled' => array_key_exists('login_panel_enabled', $input) ? (bool) $input['login_panel_enabled'] : $current['login_panel_enabled'],
            'customization_enabled' => array_key_exists('customization_enabled', $input) ? (bool) $input['customization_enabled'] : $current['customization_enabled'],
            'accounts' => $accounts,
        ];

        DB::transaction(function () use ($next, $updatedBy): void {
            foreach ($next as $key => $value) {
                DemoSetting::query()->updateOrCreate(
                    ['setting_key' => $key],
                    ['setting_value' => $value, 'updated_by' => $updatedBy],
                );
            }
        }, 3);
        $this->writePersistentSettings($next);

        return $next;
    }

    private function mergeSettings(array $base, mixed $incoming): array
    {
        if (! is_array($incoming)) {
            return $base;
        }
        foreach (['demo_enabled', 'login_panel_enabled', 'customization_enabled'] as $key) {
            if (is_bool($incoming[$key] ?? null)) {
                $base[$key] = $incoming[$key];
            }
        }
        foreach ($base['accounts'] as $role => $flags) {
            $saved = $incoming['accounts'][$role] ?? null;
            if (! is_array($saved)) {
                continue;
            }
            foreach (['show_username', 'show_password'] as $flag) {
                if (is_bool($saved[$flag] ?? null)) {
                    $base['accounts'][$role][$flag] = $saved[$flag];
                }
            }
        }

        return $base;
    }

    private function readPersistentSettings(): array
    {
        if (app()->environment('testing')) {
            return [];
        }
        $path = storage_path('app/demo-settings.json');
        if (! is_file($path)) {
            return [];
        }
        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : [];
    }

    private function writePersistentSettings(array $settings): void
    {
        if (app()->environment('testing')) {
            return;
        }
        $directory = storage_path('app');
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Unable to create the private demo settings directory.');
        }
        $path = $directory.'/demo-settings.json';
        $temporary = $path.'.'.bin2hex(random_bytes(6)).'.tmp';
        $json = json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (file_put_contents($temporary, $json, LOCK_EX) === false || ! rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException('Unable to persist demo display settings safely.');
        }
        @chmod($path, 0600);
    }

    public function isEnabled(): bool
    {
        return (bool) config('demo.enabled') && (bool) $this->settings()['demo_enabled'];
    }

    public function setDemoEnabled(bool $enabled, ?string $updatedBy = null): void
    {
        $this->update(['demo_enabled' => $enabled], $updatedBy);
    }

    public function publicPayload(): array
    {
        $settings = $this->settings();
        $accounts = [];
        foreach (config('demo.accounts', []) as $account) {
            $role = (string) ($account['role'] ?? '');
            $flags = $settings['accounts'][$role] ?? ['show_username' => false, 'show_password' => false];
            if (! $settings['login_panel_enabled'] || (! $flags['show_username'] && ! $flags['show_password'])) {
                continue;
            }
            $item = ['role' => $role, 'name' => (string) ($account['name'] ?? $role)];
            if ($flags['show_username']) {
                $item['identifier'] = (string) ($account['id'] ?? '');
            }
            if ($flags['show_password']) {
                $item['password'] = (string) ($account['password'] ?? config('demo.password'));
            }
            $accounts[] = $item;
        }

        return [
            'panel_enabled' => (bool) $settings['demo_enabled'] && (bool) $settings['login_panel_enabled'],
            'demo_enabled' => (bool) $settings['demo_enabled'],
            'customization_enabled' => (bool) $settings['customization_enabled'],
            'accounts' => $accounts,
            'reset_notice' => 'دمو عمومی و قابل بازنشانی است؛ اطلاعات واقعی وارد نکنید.',
        ];
    }

    public function customizationEnabledForOrganization(?string $organizationId): bool
    {
        if (! config('demo.enabled') || ! $organizationId) {
            return true;
        }
        try {
            $isDemo = DB::table('organizations')->where('id', $organizationId)
                ->where('slug', config('demo.organization_slug'))->exists();
        } catch (\Throwable) {
            return true;
        }

        return ! $isDemo || (bool) $this->settings()['customization_enabled'];
    }
}
