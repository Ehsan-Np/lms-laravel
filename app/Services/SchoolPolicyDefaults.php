<?php

namespace App\Services;

/**
 * Reads the central default criteria for school-configurable policies.
 * Callers must treat the result as the fallback used only when a school has
 * not stored its own policy record.
 */
final class SchoolPolicyDefaults
{
    public static function for(string $policy): array
    {
        $entry = config("school_policies.{$policy}");
        if (! is_array($entry) || ! isset($entry['values']) || ! is_array($entry['values'])) {
            throw new \InvalidArgumentException("Unknown school policy defaults: {$policy}");
        }

        return $entry['values'];
    }

    public static function status(string $policy): string
    {
        return (string) (config("school_policies.{$policy}.status") ?? 'default_unapproved');
    }
}
