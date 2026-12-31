<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class PruneOrphanedAttachmentsTest extends TestCase
{
    use RefreshDatabase;

    private function organization(): Organization
    {
        return Organization::create([
            'id' => (string) Str::ulid(),
            'name' => 'Retention school',
            'slug' => 'retention-'.Str::lower(Str::random(8)),
            'type' => 'school',
            'status' => 'active',
        ]);
    }

    private function user(string $name = 'Uploader'): User
    {
        return User::create([
            'id' => (string) Str::ulid(),
            'name' => $name,
            'password' => 'long-test-password',
            'status' => 'active',
            'password_change_required' => false,
        ]);
    }

    private function oldOrphan(Organization $organization, User $user, string $path = 'attachments/orphan.pdf'): Attachment
    {
        Storage::disk('private')->put($path, 'private bytes');
        $attachment = Attachment::create([
            'id' => (string) Str::ulid(),
            'organization_id' => $organization->id,
            'uploader_id' => $user->id,
            'disk_path' => $path,
            'original_name' => basename($path),
            'mime_type' => 'application/pdf',
            'size_bytes' => 13,
        ]);
        DB::table('attachments')->where('id', $attachment->id)->update([
            'created_at' => now()->subDays(120),
            'updated_at' => now()->subDays(120),
        ]);

        return $attachment;
    }

    public function test_automatic_cleanup_is_disabled_until_a_retention_period_is_configured_and_confirmed(): void
    {
        config(['privacy.retention.orphan_attachments_days' => null]);
        Storage::fake('private');
        $attachment = $this->oldOrphan($this->organization(), $this->user(), 'attachments/not-approved.pdf');

        $this->artisan('attachments:prune-orphans')->expectsOutputToContain('disabled')->assertSuccessful();
        $this->artisan('attachments:prune-orphans', [
            '--force' => true,
            '--confirm' => 'PRIVACY-RETENTION-EXECUTION',
        ])->expectsOutputToContain('not approved')->assertExitCode(1);
        $this->assertDatabaseHas('attachments', ['id' => $attachment->id]);
        Storage::disk('private')->assertExists($attachment->disk_path);

        config(['privacy.retention.orphan_attachments_days' => 90]);
        $this->artisan('attachments:prune-orphans', ['--force' => true])
            ->expectsOutputToContain('Confirm policy approval')->assertExitCode(1);
        $this->assertDatabaseHas('attachments', ['id' => $attachment->id]);
    }

    public function test_cleanup_is_dry_run_by_default_and_requires_explicit_confirmation_to_delete(): void
    {
        Storage::fake('private');
        $attachment = $this->oldOrphan($this->organization(), $this->user());

        $this->artisan('attachments:prune-orphans', ['--days' => 90])
            ->expectsOutputToContain('Dry run')->assertSuccessful();
        $this->assertDatabaseHas('attachments', ['id' => $attachment->id]);
        Storage::disk('private')->assertExists($attachment->disk_path);

        $this->artisan('attachments:prune-orphans', ['--days' => 90, '--force' => true])
            ->expectsOutputToContain('Confirm policy approval')->assertExitCode(1);
        $this->assertDatabaseHas('attachments', ['id' => $attachment->id]);

        $this->artisan('attachments:prune-orphans', [
            '--days' => 90,
            '--force' => true,
            '--confirm' => 'PRIVACY-RETENTION-EXECUTION',
        ])->assertSuccessful();
        $this->assertDatabaseMissing('attachments', ['id' => $attachment->id]);
        $this->assertDatabaseMissing('attachment_prune_queue', ['attachment_id' => $attachment->id]);
        Storage::disk('private')->assertMissing($attachment->disk_path);

        $this->artisan('attachments:prune-orphans', ['--days' => 10, '--force' => true])
            ->assertExitCode(2);
    }

    public function test_cleanup_never_deletes_attachment_referenced_by_message_json_even_if_links_are_malformed(): void
    {
        Storage::fake('private');
        $organization = $this->organization();
        $user = $this->user();
        $attachment = $this->oldOrphan($organization, $user, 'attachments/referenced.pdf');
        $conversation = Conversation::create([
            'id' => (string) Str::ulid(),
            'organization_id' => $organization->id,
            'type' => 'direct',
            'title' => 'Retention integrity test',
            'created_by' => $user->id,
            'is_locked' => false,
        ]);
        Message::create([
            'id' => (string) Str::ulid(),
            'conversation_id' => $conversation->id,
            'sender_id' => $user->id,
            'body' => 'The attachment id is still in this JSON array.',
            'attachments' => [$attachment->id],
            'status' => 'active',
        ]);

        config(['privacy.retention.orphan_attachments_days' => 90]);
        $this->artisan('attachments:prune-orphans', ['--days' => 90])
            ->expectsOutputToContain('0 unreferenced')->assertSuccessful();
        $this->artisan('attachments:prune-orphans', [
            '--days' => 90,
            '--force' => true,
            '--confirm' => 'PRIVACY-RETENTION-EXECUTION',
        ])->assertSuccessful();
        $this->assertDatabaseHas('attachments', ['id' => $attachment->id]);
        Storage::disk('private')->assertExists($attachment->disk_path);
    }

    public function test_failed_file_deletion_remains_queued_and_is_retried_safely(): void
    {
        $organization = $this->organization();
        $user = $this->user();
        $attachment = Attachment::create([
            'id' => (string) Str::ulid(),
            'organization_id' => $organization->id,
            'uploader_id' => $user->id,
            'disk_path' => 'attachments/retry.pdf',
            'original_name' => 'retry.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 5,
        ]);
        DB::table('attachments')->where('id', $attachment->id)->update([
            'created_at' => now()->subDays(120),
            'updated_at' => now()->subDays(120),
        ]);
        $disk = \Mockery::mock();
        $disk->shouldReceive('exists')->twice()->with('attachments/retry.pdf')->andReturn(true, false);
        $disk->shouldReceive('delete')->once()->with('attachments/retry.pdf')->andReturn(false);
        Storage::shouldReceive('disk')->twice()->with('private')->andReturn($disk);

        $options = ['--days' => 90, '--force' => true, '--confirm' => 'PRIVACY-RETENTION-EXECUTION'];
        $this->assertSame(1, Artisan::call('attachments:prune-orphans', $options));
        $this->assertDatabaseMissing('attachments', ['id' => $attachment->id]);
        $this->assertDatabaseHas('attachment_prune_queue', ['attachment_id' => $attachment->id, 'attempts' => 1]);

        $this->assertSame(0, Artisan::call('attachments:prune-orphans', $options));
        $this->assertDatabaseMissing('attachment_prune_queue', ['attachment_id' => $attachment->id]);
    }

    public function test_private_file_retry_command_processes_queued_family_document_deletions(): void
    {
        Storage::fake('private');
        $path = 'family-documents/retry/removed.pdf';
        Storage::disk('private')->put($path, 'encrypted bytes');
        $id = (string) Str::ulid();
        DB::table('attachment_prune_queue')->insert([
            'id' => (string) Str::ulid(),
            'attachment_id' => $id,
            'disk_path' => $path,
            'attempts' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('private-files:prune-queue')->assertSuccessful();
        Storage::disk('private')->assertMissing($path);
        $this->assertDatabaseMissing('attachment_prune_queue', ['attachment_id' => $id]);
    }
}
