<?php

namespace App\Services;

use Carbon\CarbonImmutable;

final class AuditChainHasher
{
    public function chainKey(?string $organizationId): string
    {
        return hash('sha256', $organizationId === null ? 'global' : 'organization:'.$organizationId);
    }

    public function payload(array $event): array
    {
        return ['chain_key' => (string) $event['chain_key'], 'id' => (string) $event['id'], 'organization_id' => $event['organization_id'] === null ? null : (string) $event['organization_id'], 'actor_id' => $event['actor_id'] === null ? null : (string) $event['actor_id'], 'event_key' => (string) $event['event_key'], 'subject_type' => $event['subject_type'] === null ? null : (string) $event['subject_type'], 'subject_id' => $event['subject_id'] === null ? null : (string) $event['subject_id'], 'metadata' => $this->canonicalize($event['metadata'] ?? []), 'ip_hash' => $event['ip_hash'] === null ? null : (string) $event['ip_hash'], 'occurred_at' => ($event['occurred_at'] instanceof \DateTimeInterface ? CarbonImmutable::instance($event['occurred_at']) : CarbonImmutable::parse((string) $event['occurred_at']))->toIso8601String()];
    }

    public function hash(array $event, ?string $previousHash): string
    {
        $payload = $this->payload($event);
        $canonical = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);

        return hash('sha256', ($previousHash ?? 'GENESIS')."\n".$canonical);
    }

    private function canonicalize(mixed $value): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return CarbonImmutable::instance($value)->toIso8601String();
        }if ($value instanceof \JsonSerializable) {
            $value = $value->jsonSerialize();
        } elseif (is_object($value)) {
            $value = get_object_vars($value);
        }if (! is_array($value)) {
            return $value;
        }if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }foreach ($value as $key => $item) {
            $value[$key] = $this->canonicalize($item);
        }

        return $value;
    }
}
