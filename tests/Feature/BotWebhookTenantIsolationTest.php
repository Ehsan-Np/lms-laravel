<?php

namespace Tests\Feature;

use App\Models\BotConnection;
use App\Models\BotLinkToken;
use App\Models\Organization;
use App\Models\OrganizationIntegration;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\Notifications\Bots\BotGateway;
use App\Services\Notifications\Bots\BotGatewayFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class BotWebhookTenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    private function organization(string $name, string $secret): Organization
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => $name, 'slug' => 'webhook-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
        OrganizationIntegration::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'provider' => 'bot_telegram', 'credentials' => ['bot_token' => 'fake-token', 'webhook_secret' => $secret], 'enabled' => true]);

        return $org;
    }

    public function test_link_tokens_are_bound_to_tenant_secret_and_single_use_on_public_webhook(): void
    {
        $first = $this->organization('Webhook tenant A', 'tenant-A-secret-123456');
        $second = $this->organization('Webhook tenant B', 'tenant-B-secret-abcdef');
        $user = User::create(['id' => (string) Str::ulid(), 'name' => 'Bot owner', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $first->id, 'user_id' => $user->id, 'role_key' => 'teacher', 'permissions' => [], 'status' => 'active']);
        $plainToken = Str::random(48);
        $token = BotLinkToken::create([
            'id' => (string) Str::ulid(), 'organization_id' => $first->id, 'user_id' => $user->id, 'platform' => 'telegram',
            'token_hash' => hash_hmac('sha256', $plainToken, (string) config('app.key')), 'expires_at' => now()->addMinutes(10),
        ]);

        $bot = Mockery::mock(BotGateway::class);
        $bot->shouldReceive('sendText')->once()->with('chat-501', Mockery::type('string'), ['bot_token' => 'fake-token', 'webhook_secret' => 'tenant-A-secret-123456'])->andReturn([]);
        $factory = Mockery::mock(BotGatewayFactory::class);
        $factory->shouldReceive('make')->once()->with('telegram')->andReturn($bot);
        $this->instance(BotGatewayFactory::class, $factory);
        $payload = ['message' => ['text' => '/start '.$plainToken, 'chat' => ['id' => 'chat-501'], 'from' => ['id' => 'user-901']]];

        $this->postJson('/api/bots/webhook/'.$second->id.'/telegram', $payload, ['X-Bot-Webhook-Secret' => 'tenant-A-secret-123456'])->assertForbidden();
        $this->postJson('/api/bots/webhook/'.$second->id.'/telegram', $payload, ['X-Bot-Webhook-Secret' => 'tenant-B-secret-abcdef'])->assertOk()->assertJsonPath('ok', true);
        $this->assertDatabaseMissing('bot_connections', ['organization_id' => $second->id, 'user_id' => $user->id]);
        $this->assertNull($token->fresh()->used_at);

        $this->postJson('/api/bots/webhook/'.$first->id.'/telegram', $payload, ['X-Bot-Webhook-Secret' => 'tenant-A-secret-123456'])->assertOk();
        $this->assertNotNull($token->fresh()->used_at);
        $this->assertDatabaseHas('bot_connections', ['organization_id' => $first->id, 'user_id' => $user->id, 'platform' => 'telegram', 'external_chat_id' => 'chat-501', 'status' => 'active']);
        $this->assertSame(1, BotConnection::where('organization_id', $first->id)->where('user_id', $user->id)->count());

        $this->postJson('/api/bots/webhook/'.$first->id.'/telegram', $payload, ['X-Bot-Webhook-Secret' => 'tenant-A-secret-123456'])->assertOk();
        $this->assertSame(1, BotConnection::where('organization_id', $first->id)->where('user_id', $user->id)->count());
    }

    public function test_webhook_does_not_complete_link_after_the_users_tenant_membership_expires(): void
    {
        $org = $this->organization('Expired membership bot tenant', 'expired-membership-secret-123');
        $user = User::create(['id' => (string) Str::ulid(), 'name' => 'Former tenant member', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        $membership = OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $user->id, 'role_key' => 'teacher', 'permissions' => [], 'status' => 'active', 'ends_at' => now()->addHour()]);
        $plain = Str::random(48);
        $link = BotLinkToken::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $user->id, 'platform' => 'telegram', 'token_hash' => hash_hmac('sha256', $plain, (string) config('app.key')), 'expires_at' => now()->addMinutes(10)]);
        $membership->update(['ends_at' => now()->subSecond()]);
        $factory = Mockery::mock(BotGatewayFactory::class);
        $factory->shouldNotReceive('make');
        $this->instance(BotGatewayFactory::class, $factory);
        $payload = ['message' => ['text' => '/start '.$plain, 'chat' => ['id' => 'expired-chat-201'], 'from' => ['id' => 'user-201']]];
        $this->postJson('/api/bots/webhook/'.$org->id.'/telegram', $payload, ['X-Bot-Webhook-Secret' => 'expired-membership-secret-123'])->assertOk()->assertJsonPath('ok', true);
        $this->assertDatabaseMissing('bot_connections', ['organization_id' => $org->id, 'user_id' => $user->id, 'platform' => 'telegram']);
        $this->assertNull($link->fresh()->used_at);
    }

    public function test_webhook_refuses_to_link_a_user_who_only_belongs_to_another_tenant(): void
    {
        $target = $this->organization('Bot link target tenant', 'target-bot-secret-789');
        $home = $this->organization('Bot user home tenant', 'home-bot-secret-321');
        $user = User::create(['id' => (string) Str::ulid(), 'name' => 'Foreign bot account', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $home->id, 'user_id' => $user->id, 'role_key' => 'teacher', 'permissions' => [], 'status' => 'active']);
        $plain = Str::random(48);
        $link = BotLinkToken::create(['id' => (string) Str::ulid(), 'organization_id' => $target->id, 'user_id' => $user->id, 'platform' => 'telegram', 'token_hash' => hash_hmac('sha256', $plain, (string) config('app.key')), 'expires_at' => now()->addMinutes(10)]);
        $factory = Mockery::mock(BotGatewayFactory::class);
        $factory->shouldNotReceive('make');
        $this->instance(BotGatewayFactory::class, $factory);
        $payload = ['message' => ['text' => '/start '.$plain, 'chat' => ['id' => 'foreign-chat-302'], 'from' => ['id' => 'user-302']]];
        $this->postJson('/api/bots/webhook/'.$target->id.'/telegram', $payload, ['X-Bot-Webhook-Secret' => 'target-bot-secret-789'])->assertOk()->assertJsonPath('ok', true);
        $this->assertDatabaseMissing('bot_connections', ['organization_id' => $target->id, 'user_id' => $user->id, 'platform' => 'telegram']);
        $this->assertNull($link->fresh()->used_at);
    }

    public function test_webhook_requires_enabled_integration_and_rejects_unsupported_platforms(): void
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'No bot integration', 'slug' => 'no-bot-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
        $this->postJson('/api/bots/webhook/'.$org->id.'/telegram', [], ['X-Bot-Webhook-Secret' => 'any-secret'])->assertNotFound();
        $this->postJson('/api/bots/webhook/'.$org->id.'/unknown', [], ['X-Bot-Webhook-Secret' => 'any-secret'])->assertNotFound();
    }
}
