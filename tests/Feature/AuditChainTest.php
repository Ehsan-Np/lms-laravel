<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Organization;
use App\Models\User;
use App\Services\AuditChainHasher;
use App\Services\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

class AuditChainTest extends TestCase
{
    use RefreshDatabase;

    private function organization(): Organization
    {
        return Organization::create(['id' => (string) Str::ulid(), 'name' => 'Chain school', 'slug' => 'chain-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
    }

    private function user(): User
    {
        return User::create(['id' => (string) Str::ulid(), 'name' => 'Chain actor', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
    }

    public function test_audit_logger_appends_hash_linked_events_and_verifier_accepts_them(): void
    {
        $org = $this->organization();
        $user = $this->user();
        $this->actingAs($user);
        $logger = app(AuditLogger::class);
        $first = $logger->record('family.created', (string) $org->id, null, ['student_count' => 1]);
        $second = $logger->record('family.updated', (string) $org->id, null, ['student_count' => 2]);
        $this->assertNull($first->previous_hash);
        $this->assertSame($first->record_hash, $second->previous_hash);
        $this->assertSame(0, Artisan::call('audit:verify-chain', ['--organization' => $org->id]));
    }

    public function test_audit_events_are_immutable_through_eloquent(): void
    {
        $org = $this->organization();
        $user = $this->user();
        $this->actingAs($user);
        $event = app(AuditLogger::class)->record('family.created', (string) $org->id);
        $this->expectException(LogicException::class);
        $event->event_key = 'changed';
        $event->save();
    }

    public function test_verifier_detects_tampered_audit_metadata(): void
    {
        $org = $this->organization();
        $user = $this->user();
        $this->actingAs($user);
        $event = app(AuditLogger::class)->record('family.created', (string) $org->id, null, ['student_count' => 1]);
        AuditEvent::whereKey($event->id)->update(['metadata' => json_encode(['student_count' => 99])]);
        $this->assertSame(1, Artisan::call('audit:verify-chain', ['--organization' => $org->id]));
    }

    public function test_verifier_detects_deleted_tail_event_using_chain_head(): void
    {
        $org = $this->organization();
        $user = $this->user();
        $this->actingAs($user);
        $event = app(AuditLogger::class)->record('family.created', (string) $org->id);
        AuditEvent::whereKey($event->id)->delete();
        $this->assertSame(1, Artisan::call('audit:verify-chain', ['--organization' => $org->id]));
    }

    public function test_audit_hasher_is_independent_of_metadata_key_order(): void
    {
        $hasher = app(AuditChainHasher::class);
        $base = ['id' => (string) Str::ulid(), 'chain_key' => $hasher->chainKey(null), 'organization_id' => null, 'actor_id' => null, 'event_key' => 'system.event', 'subject_type' => null, 'subject_id' => null, 'metadata' => ['b' => 2, 'a' => ['z' => 1, 'x' => 3]], 'ip_hash' => null, 'occurred_at' => now()];
        $reordered = $base;
        $reordered['metadata'] = ['a' => ['x' => 3, 'z' => 1], 'b' => 2];
        $this->assertSame($hasher->hash($base, null), $hasher->hash($reordered, null));
    }
}
