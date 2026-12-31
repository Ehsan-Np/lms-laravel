<?php

namespace App\Services;

use App\Models\CustomTextOverride;
use App\Models\Organization;
use Illuminate\Support\Facades\DB;

class CustomizationService
{
    public const PLATFORM_SCOPE = 'platform';

    public function normalizeText(string $text): string
    {
        return (string) preg_replace('/\s+/u', ' ', trim(str_replace(["\r\n", "\r"], "\n", $text)));
    }

    public function sourceHash(string $text): string
    {
        return hash('sha256', $this->normalizeText($text));
    }

    /** @return array<string, string> */
    public function textOverrides(?string $organizationId, string $locale = 'fa'): array
    {
        $includeTenant = $organizationId !== null
            && app(DemoSettingsService::class)->customizationEnabledForOrganization($organizationId);
        $scopeKeys = $includeTenant ? [self::PLATFORM_SCOPE, $organizationId] : [self::PLATFORM_SCOPE];
        $rows = CustomTextOverride::query()
            ->whereIn('scope_key', $scopeKeys)
            ->where('locale', $locale)
            ->get(['scope_key', 'source_text', 'replacement_text'])
            ->sortBy(fn (CustomTextOverride $row) => $row->scope_key === self::PLATFORM_SCOPE ? 0 : 1);

        $overrides = [];
        foreach ($rows as $row) {
            $overrides[$this->normalizeText($row->source_text)] = $row->replacement_text;
        }

        return $overrides;
    }

    public function translate(string $source, ?string $organizationId = null, string $locale = 'fa'): string
    {
        $normalized = $this->normalizeText($source);

        return $this->textOverrides($organizationId, $locale)[$normalized] ?? $source;
    }

    /** @return array<string, mixed> */
    public function branding(?Organization $organization): array
    {
        $platform = $this->platformSettings('branding');
        $tenant = is_array($organization?->branding)
            && app(DemoSettingsService::class)->customizationEnabledForOrganization($organization->id)
                ? $organization->branding
                : [];

        return $this->sanitizeBranding(array_replace($this->defaultBranding(), $platform, $tenant));
    }

    /** @return array<string, mixed> */
    public function publicPayload(?Organization $organization): array
    {
        return [
            'organization_id' => $organization?->id,
            'organization_name' => $organization?->name,
            'branding' => $this->branding($organization),
            'text_overrides' => $this->textOverrides($organization?->id),
            'locale' => 'fa',
        ];
    }

    /** @param array<string, mixed> $branding @return array<string, mixed> */
    public function sanitizeBranding(array $branding): array
    {
        $allowed = ['app_name', 'tagline', 'logo_url', 'favicon_url', 'primary_color', 'accent_color', 'font_family', 'login_title', 'footer_text'];
        $result = [];
        foreach ($allowed as $key) {
            if (! array_key_exists($key, $branding)) {
                continue;
            }
            $value = is_string($branding[$key]) ? trim($branding[$key]) : '';
            if (in_array($key, ['primary_color', 'accent_color'], true)) {
                if (preg_match('/\A#[0-9a-fA-F]{6}\z/', $value) !== 1) {
                    continue;
                }
                $result[$key] = strtolower($value);

                continue;
            }
            if (in_array($key, ['logo_url', 'favicon_url'], true)) {
                if ($value !== '' && ! $this->isSafeAssetPath($value)) {
                    $result[$key] = '';

                    continue;
                }
                $result[$key] = $value;

                continue;
            }
            if ($key === 'font_family' && ! $this->isSafeFontFamily($value)) {
                continue;
            }
            $result[$key] = mb_substr($value, 0, $key === 'footer_text' ? 500 : 180);
        }

        return $result;
    }

    public function saveText(string $scopeKey, string $sourceText, string $replacementText, string $locale, ?string $userId): void
    {
        $normalizedSource = $this->normalizeText($sourceText);
        $normalizedReplacement = $this->normalizeText($replacementText);
        $hash = $this->sourceHash($normalizedSource);

        if ($normalizedReplacement === '') {
            CustomTextOverride::query()->where('scope_key', $scopeKey)->where('locale', $locale)->where('source_hash', $hash)->delete();

            return;
        }

        CustomTextOverride::query()->updateOrCreate(
            ['scope_key' => $scopeKey, 'locale' => $locale, 'source_hash' => $hash],
            ['source_text' => $normalizedSource, 'replacement_text' => $normalizedReplacement, 'updated_by' => $userId],
        );
    }

    /** @return array<string, mixed> */
    private function defaultBranding(): array
    {
        return [
            'app_name' => (string) config('app.name', 'مدرسه‌یار'),
            'tagline' => '',
            'logo_url' => '',
            'favicon_url' => '',
            'primary_color' => '#2463eb',
            'accent_color' => '#19a1a8',
            'font_family' => 'Vazirmatn',
            'login_title' => 'ورود به سامانه',
            'footer_text' => '',
        ];
    }

    /** @return array<string, mixed> */
    private function platformSettings(string $key): array
    {
        try {
            $value = DB::table('platform_customization_settings')->where('setting_key', $key)->value('setting_value');
            if (! is_string($value) || $value === '') {
                return [];
            }
            $decoded = json_decode($value, true);

            return is_array($decoded) ? $decoded : [];
        } catch (\Throwable) {
            return [];
        }
    }

    private function isSafeAssetPath(string $value): bool
    {
        if ($value === '') {
            return true;
        }

        return str_starts_with($value, '/')
            && ! str_starts_with($value, '//')
            && ! str_contains($value, '\\')
            && ! str_contains($value, '..')
            && preg_match('/\A\/[A-Za-z0-9._~\/-]{1,240}\z/', $value) === 1;
    }

    private function isSafeFontFamily(string $value): bool
    {
        return $value === '' || preg_match('/\A[A-Za-z0-9 _-]{1,80}\z/', $value) === 1;
    }
}
