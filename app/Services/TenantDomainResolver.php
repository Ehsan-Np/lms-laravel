<?php

namespace App\Services;

use App\Models\Organization;
use Illuminate\Http\Request;

class TenantDomainResolver
{
    public function host(Request $request): ?Organization
    {
        return $this->forHost($request->getHost());
    }

    public function forHost(string $host): ?Organization
    {
        $normalized = $this->normalize($host);
        if ($normalized === null) {
            return null;
        }

        return Organization::query()
            ->where('status', 'active')
            ->whereRaw('LOWER(domain) = ?', [$normalized])
            ->first();
    }

    public function normalize(string $host): ?string
    {
        $host = strtolower(rtrim(trim($host), '.'));
        if ($host === '' || strlen($host) > 253 || str_contains($host, '/') || str_contains($host, ':') || str_contains($host, '@')) {
            return null;
        }

        if (function_exists('idn_to_ascii') && preg_match('/[^\x20-\x7E]/', $host) === 1) {
            $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if ($ascii === false) {
                return null;
            }
            $host = strtolower($ascii);
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return null;
        }

        if (preg_match('/\A(?=.{1,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))*\z/', $host) !== 1) {
            return null;
        }

        return $host;
    }
}
