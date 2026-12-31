<?php

namespace Tests\Feature;

use App\Jobs\DeliverNotification;
use App\Models\LmsNotification;
use App\Models\NotificationDelivery;
use App\Models\Organization;
use App\Models\User;
use App\Services\Notifications\Bots\BotGatewayFactory;
use App\Services\Notifications\Sms\SmsGatewayFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class NotificationDeliveryRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private function pendingDelivery(string $status, string $age = '20 minutes'): NotificationDelivery
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Delivery school', 'slug' => 'delivery-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
        $user = User::create(['id' => (string) Str::ulid(), 'name' => 'Recipient', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        $notification = LmsNotification::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'recipient_id' => $user->id, 'event_key' => 'test.delivery', 'title' => 'Test', 'body' => 'Message']);
        $timestamp = now()->sub($age);
        $delivery = NotificationDelivery::create(['id' => (string) Str::ulid(), 'notification_id' => $notification->id, 'channel' => 'sms', 'provider' => 'kavenegar', 'status' => $status, 'attempts' => 1]);
        DB::table('notification_deliveries')->where('id', $delivery->id)->update(['created_at' => $timestamp, 'updated_at' => $timestamp]);

        return $delivery->fresh();
    }

    public function test_stale_sending_deliveries_are_requeued_but_recent_claims_are_not(): void
    {
        Queue::fake();
        $stale = $this->pendingDelivery('sending', '20 minutes');
        $recent = $this->pendingDelivery('sending', '2 minutes');
        Artisan::call('notifications:recover-stale', ['--minutes' => 15]);
        $this->assertSame('retrying', $stale->fresh()->status);
        $this->assertSame('sending', $recent->fresh()->status);
        Queue::assertPushed(DeliverNotification::class, 1);
        Queue::assertPushed(DeliverNotification::class, fn (DeliverNotification $job) => $job->deliveryId === $stale->id);
    }

    public function test_claimed_delivery_is_not_sent_twice_by_a_duplicate_job(): void
    {
        $delivery = $this->pendingDelivery('sending', '1 minute');
        $bots = \Mockery::mock(BotGatewayFactory::class);
        $sms = \Mockery::mock(SmsGatewayFactory::class);
        $bots->shouldNotReceive('make');
        $sms->shouldNotReceive('make');
        (new DeliverNotification($delivery->id))->handle($bots, $sms);
        $this->assertSame('sending', $delivery->fresh()->status);
        $this->assertSame(1, (int) $delivery->fresh()->attempts);
    }
}
