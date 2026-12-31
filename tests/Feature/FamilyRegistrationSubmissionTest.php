<?php

namespace Tests\Feature;

use App\Models\FamilyDocument;
use App\Models\Organization;
use App\Models\OtpChallenge;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class FamilyRegistrationSubmissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_requires_at_least_one_student_identifier_before_consuming_otp(): void
    {
        $challengeId = (string) Str::ulid();
        $this->postJson('/api/registrations/family', ['challenge_id' => $challengeId, 'organization_slug' => 'school', 'parent' => ['name' => 'Parent', 'national_id' => '1234567890', 'phone' => '09120000000', 'relationship' => 'mother'], 'second_parent' => ['name' => 'Second', 'national_id' => '1234567891', 'phone' => '09121111111', 'relationship' => 'father', 'is_deceased' => false], 'students' => [['first_name' => 'Student', 'last_name' => 'Test']]])->assertUnprocessable()->assertJsonValidationErrors(['students']);
    }

    public function test_verified_public_registration_can_attach_encrypted_official_documents_before_account_activation(): void
    {
        Storage::fake('private');
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Registration documents', 'slug' => 'registration-docs-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $challenge = OtpChallenge::create(['id' => (string) Str::ulid(), 'phone' => '09120000000', 'purpose' => 'guardian_registration', 'code_hash' => hash('sha256', '123456'), 'attempts' => 0, 'expires_at' => now()->addMinutes(10), 'verified_at' => now(), 'provider' => 'test']);
        $payload = ['challenge_id' => $challenge->id, 'organization_slug' => $org->slug, 'parent' => ['name' => 'Parent', 'national_id' => '1234567890', 'phone' => '09120000000', 'relationship' => 'mother'], 'second_parent' => ['name' => 'Second parent', 'national_id' => '1234567891', 'phone' => '09121111111', 'relationship' => 'father', 'is_deceased' => false], 'students' => [['first_name' => 'Student', 'last_name' => 'Learner', 'student_number' => 'REG-DOC-1', 'health_profile' => ['conditions' => [['name' => 'Asthma', 'severity' => 'unknown', 'notes' => '']], 'notes' => ''], 'insurance_profile' => ['basic' => ['status' => 'unknown'], 'supplemental' => ['status' => 'unknown']], 'support_profile' => []]]];
        $file = UploadedFile::fake()->create('student-id.pdf', 120, 'application/pdf');
        $expectedContents = $file->get();
        $response = $this->withHeaders(['Accept' => 'application/json'])->post('/api/registrations/family', ['payload' => json_encode($payload, JSON_UNESCAPED_UNICODE), 'documents' => [['document_type' => 'identity', 'student_index' => 0, 'file' => $file]]])->assertCreated();
        $familyId = $response->json('family_id');
        $document = FamilyDocument::where('family_id', $familyId)->firstOrFail();
        Storage::disk('private')->assertExists($document->disk_path);
        $encrypted = Storage::disk('private')->get($document->disk_path);
        $this->assertNotSame($expectedContents, $encrypted);
        $this->assertSame($expectedContents, Crypt::decryptString($encrypted));
        $this->assertSame('pending', $document->review_status);
        $this->assertSame('identity', $document->document_type);
        $this->assertDatabaseHas('audit_events', ['organization_id' => $org->id, 'event_key' => 'family.document_uploaded']);
    }
}
