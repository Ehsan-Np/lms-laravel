<?php

namespace App\Console\Commands;

use App\Models\AuditEvent;
use App\Services\AuditChainHasher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class VerifyAuditChain extends Command
{
    protected $signature = 'audit:verify-chain {--organization= : Verify only the chain rooted at this organization ULID}';

    protected $description = 'Verify append-only audit event hashes and predecessor links.';

    public function handle(AuditChainHasher $hasher): int
    {
        $organization = $this->option('organization');
        if ($organization !== null && ! Str::isUlid($organization)) {
            $this->error('--organization must be a ULID.');

            return self::INVALID;
        }$query = AuditEvent::query();
        if ($organization !== null) {
            $query->where('chain_key', $hasher->chainKey($organization));
        }$verified = 0;
        $errors = [];
        $last = [];
        $query->orderBy('chain_key')->orderBy('occurred_at')->orderBy('id')->chunk(500, function ($events) use ($hasher, &$verified, &$errors, &$last) {
            foreach ($events as $event) {
                $key = (string) $event->chain_key;
                $previous = $last[$key] ?? null;
                if ($event->previous_hash !== $previous) {
                    $errors[] = ['id' => $event->id, 'reason' => 'previous_hash_mismatch'];
                    if (count($errors) >= 20) {
                        return false;
                    }
                }$attributes = $event->getAttributes();
                $attributes['metadata'] = $event->metadata ?? [];
                $expected = $hasher->hash($attributes, $previous);
                if (! $event->record_hash || ! hash_equals((string) $event->record_hash, $expected)) {
                    $errors[] = ['id' => $event->id, 'reason' => 'record_hash_mismatch'];
                    if (count($errors) >= 20) {
                        return false;
                    }
                }$last[$key] = (string) $event->record_hash;
                $verified++;
            }
        });
        $headQuery = DB::table('audit_chain_heads');
        if ($organization !== null) {
            $headQuery->where('chain_key', $hasher->chainKey($organization));
        }foreach ($headQuery->get() as $head) {
            if (($last[$head->chain_key] ?? null) !== $head->last_hash) {
                $errors[] = ['id' => $head->chain_key, 'reason' => 'chain_head_mismatch'];
                if (count($errors) >= 20) {
                    break;
                }
            }
        }foreach ($last as $key => $hash) {
            if (! DB::table('audit_chain_heads')->where('chain_key', $key)->exists()) {
                $errors[] = ['id' => $key, 'reason' => 'chain_head_missing'];
                if (count($errors) >= 20) {
                    break;
                }
            }
        }
        if ($errors) {
            $this->error('Audit chain verification failed. Checked '.$verified.' records; first discrepancies:');
            foreach ($errors as $error) {
                $this->line($error['id'].' '.$error['reason']);
            }

            return self::FAILURE;
        }$this->info('Verified '.$verified.' append-only audit records across '.count($last).' chain(s).');

        return self::SUCCESS;
    }
}
