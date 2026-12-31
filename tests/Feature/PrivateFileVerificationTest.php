<?php

namespace Tests\Feature;

use App\Models\Family;
use App\Models\FamilyDocument;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class PrivateFileVerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_private_file_verifier_decrypts_active_documents_and_fails_closed_on_missing_or_invalid_ciphertext(): void
    {
        Storage::fake('private');
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Private verify', 'slug' => 'private-verify-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $user = User::create(['id' => (string) Str::ulid(), 'name' => 'Private file owner', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        $family = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $user->id, 'title' => 'Private files', 'registration_status' => 'approved']);
        $path = 'family-documents/'.$org->id.'/verify.enc';
        Storage::disk('private')->put($path, Crypt::encryptString('sensitive test content'));
        FamilyDocument::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'family_id' => $family->id, 'uploaded_by' => $user->id, 'document_type' => 'identity', 'disk_path' => $path, 'original_name' => 'redacted.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 25, 'review_status' => 'accepted']);
        $this->artisan('private-files:verify')->expectsOutputToContain('1 active encrypted family document(s)')->assertExitCode(0);
        Storage::disk('private')->put($path, 'not-encrypted-ciphertext');
        $this->artisan('private-files:verify')->expectsOutputToContain('1 failure(s)')->assertExitCode(1);
    }
}
