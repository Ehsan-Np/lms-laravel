<?php

namespace App\Services;

use App\Models\AuditEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AuditLogger
{
    public function __construct(private readonly AuditChainHasher $hasher) {}

    private function sanitizeMetadata(mixed $metadata): mixed
    {
        if ($metadata instanceof \JsonSerializable) {
            $metadata = $metadata->jsonSerialize();
        } elseif (is_object($metadata)) {
            $metadata = get_object_vars($metadata);
        }if (! is_array($metadata)) {
            return $metadata;
        }$safe = [];
        foreach ($metadata as $key => $value) {
            if (is_string($key)) {
                $normalized = strtolower(preg_replace('/[^a-z0-9]/i', '', $key));
                if (in_array($normalized, ['ip', 'iphash', 'address', 'postalcode', 'zipcode'], true) || preg_match('/(password|secret|token|credential|authorization|otp|phone|email|nationalid|healthprofile|insuranceprofile|supportprofile|payload|body|ipaddress|iphash|firstname|lastname|fullname|birth|dob|studentid|guardianid|familyid|medical|diagnos|disability)/', $normalized)) {
                    continue;
                }
            }$safe[$key] = $this->sanitizeMetadata($value);
        }

        return $safe;
    }

    public function record(string $event, ?string $organizationId = null, mixed $subject = null, array $metadata = []): AuditEvent
    {
        $request = request();
        $ip = (string) $request->ip();
        $id = (string) Str::ulid();
        $chainKey = $this->hasher->chainKey($organizationId);
        $eventData = ['id' => $id, 'chain_key' => $chainKey, 'organization_id' => $organizationId, 'actor_id' => auth()->id(), 'event_key' => $event, 'subject_type' => is_object($subject) ? $subject::class : null, 'subject_id' => is_object($subject) && method_exists($subject, 'getKey') ? (string) $subject->getKey() : null, 'metadata' => $this->sanitizeMetadata($metadata), 'ip_hash' => $ip ? hash_hmac('sha256', $ip, (string) config('app.key')) : null];

        return DB::transaction(function () use ($chainKey, $eventData) {
            DB::table('audit_chain_heads')->insertOrIgnore(['chain_key' => $chainKey, 'last_hash' => null, 'updated_at' => now()]);
            $head = DB::table('audit_chain_heads')->where('chain_key', $chainKey)->lockForUpdate()->first();
            $previous = $head?->last_hash;
            $eventData['occurred_at'] = now();
            $recordHash = $this->hasher->hash($eventData, $previous);
            $audit = AuditEvent::create($eventData + ['previous_hash' => $previous, 'record_hash' => $recordHash]);
            DB::table('audit_chain_heads')->where('chain_key', $chainKey)->update(['last_hash' => $recordHash, 'updated_at' => now()]);

            return $audit;
        }, 3);
    }
}
