<?php

namespace App\Services;

use App\Models\Organization;
use InvalidArgumentException;

final class FeatureRegistry
{
    /** @return array<string, array{label:string,enabled:bool,global_enabled:bool,override:?bool,mutable:bool}> */
    public function catalog(?Organization $organization = null): array
    {
        $catalog = [];
        $overrides = $organization?->settings['features'] ?? [];

        foreach (config('features.modules', []) as $key => $definition) {
            $globalEnabled = (bool) ($definition['enabled'] ?? false);
            $override = is_array($overrides) && array_key_exists($key, $overrides) && is_bool($overrides[$key])
                ? $overrides[$key]
                : null;
            $catalog[$key] = [
                'label' => (string) ($definition['label'] ?? $key),
                'enabled' => $globalEnabled && ($override ?? true),
                'global_enabled' => $globalEnabled,
                'override' => $override,
                'mutable' => $globalEnabled && (bool) ($definition['tenant_toggleable'] ?? false),
            ];
        }

        return $catalog;
    }

    public function enabled(string $module, ?Organization $organization = null): bool
    {
        $definition = config("features.modules.{$module}");
        if (! is_array($definition) || ! (bool) ($definition['enabled'] ?? false)) {
            return false;
        }

        if ($organization === null) {
            return true;
        }

        $override = data_get($organization->settings, "features.{$module}");

        return ! is_bool($override) || $override;
    }

    /** @param array<string, bool> $features */
    public function updateOrganization(Organization $organization, array $features): array
    {
        $settings = $organization->settings ?? [];
        $overrides = is_array($settings['features'] ?? null) ? $settings['features'] : [];

        foreach ($features as $key => $enabled) {
            $definition = config("features.modules.{$key}");
            if (! is_array($definition) || ! (bool) ($definition['tenant_toggleable'] ?? false)) {
                throw new InvalidArgumentException("Unknown or non-configurable module: {$key}");
            }
            if (! (bool) ($definition['enabled'] ?? false) && $enabled) {
                throw new InvalidArgumentException("Module {$key} is disabled globally and cannot be enabled by an organization.");
            }

            // Store only a tenant-level opt-out. Global defaults remain the source of truth.
            if ($enabled) {
                unset($overrides[$key]);
            } else {
                $overrides[$key] = false;
            }
        }

        if ($overrides === []) {
            unset($settings['features']);
        } else {
            $settings['features'] = $overrides;
        }
        $organization->settings = $settings;
        $organization->save();

        return $this->catalog($organization->fresh());
    }
}
