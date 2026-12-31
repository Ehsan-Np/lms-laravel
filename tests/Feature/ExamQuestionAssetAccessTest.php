<?php

namespace Tests\Feature;

use App\Models\ExamQuestionAsset;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\TestCase;

class ExamQuestionAssetAccessTest extends TestCase
{
    use RefreshDatabase;

    private function organization(string $slug = 'exam-media'): Organization
    {
        return Organization::create([
            'id' => (string) Str::ulid(),
            'name' => 'Exam media school',
            'slug' => $slug.'-'.Str::lower(Str::random(7)),
            'type' => 'school',
            'status' => 'active',
        ]);
    }

    private function user(string $name): User
    {
        return User::create([
            'id' => (string) Str::ulid(),
            'name' => $name,
            'password' => 'long-test-password',
            'status' => 'active',
            'password_change_required' => false,
        ]);
    }

    private function media(Organization $organization, User $uploader, string $content = '0123456789'): ExamQuestionAsset
    {
        $id = (string) Str::ulid();
        $path = 'exam-questions/'.$organization->id.'/'.$id.'.mp3';
        Storage::disk('private')->put($path, $content);

        return ExamQuestionAsset::create([
            'id' => $id,
            'organization_id' => $organization->id,
            'uploaded_by' => $uploader->id,
            'storage_path' => $path,
            'original_name' => 'question-audio.mp3',
            'mime_type' => 'audio/mpeg',
            'size_bytes' => strlen($content),
            'sha256' => hash('sha256', $content),
        ]);
    }

    public function test_signed_exam_media_serves_ranges_without_login_and_rejects_tampered_or_expired_links(): void
    {
        Storage::fake('private');
        $organization = $this->organization();
        $uploader = $this->user('Exam author');
        $asset = $this->media($organization, $uploader);
        $url = URL::temporarySignedRoute('api.exam-question-assets.show', now()->addMinutes(5), ['asset' => $asset->id]);

        $this->get($url)->assertOk()->assertHeader('Content-Type', 'audio/mpeg')->assertStreamedContent('0123456789');
        $this->call('GET', $url, [], [], [], ['HTTP_RANGE' => 'bytes=2-5'])
            ->assertStatus(206)->assertHeader('Content-Range', 'bytes 2-5/10')->assertHeader('Content-Length', '4');
        $this->get($url.'&signature=invalid')->assertForbidden();
        $expired = URL::temporarySignedRoute('api.exam-question-assets.show', now()->subMinute(), ['asset' => $asset->id]);
        $this->get($expired)->assertForbidden();
    }

    public function test_signed_exam_media_respects_the_tenant_module_switch(): void
    {
        Storage::fake('private');
        $organization = $this->organization();
        $uploader = $this->user('Exam author');
        $asset = $this->media($organization, $uploader);
        $organization->update(['settings' => ['features' => ['exams' => false]]]);
        $url = URL::temporarySignedRoute('api.exam-question-assets.show', now()->addMinutes(5), ['asset' => $asset->id]);

        $this->get($url)->assertNotFound()->assertJsonPath('module', 'exams');
    }

    public function test_exam_author_can_upload_a_valid_image_to_private_storage_and_get_a_signed_preview(): void
    {
        Storage::fake('private');
        $organization = $this->organization();
        $teacher = $this->user('Exam author');
        OrganizationMembership::create([
            'id' => (string) Str::ulid(),
            'organization_id' => $organization->id,
            'user_id' => $teacher->id,
            'role_key' => 'teacher',
            'permissions' => [],
            'status' => 'active',
        ]);
        $headers = ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'teacher'];
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/p8sAAAAASUVORK5CYII=', true);
        $this->assertNotFalse($png);

        $response = $this->actingAs($teacher)->withHeaders($headers)->post('/api/exams/assets', [
            'file' => UploadedFile::fake()->createWithContent('question.png', $png),
            'alt' => 'A one-pixel diagram',
        ]);
        $response->assertCreated()->assertJsonPath('alt', 'A one-pixel diagram')->assertJsonPath('mime_type', 'image/png');
        $asset = ExamQuestionAsset::whereKey($response->json('asset_id'))->firstOrFail();
        Storage::disk('private')->assertExists($asset->storage_path);
        $this->assertDatabaseHas('audit_events', ['event_key' => 'exam.question_asset_uploaded', 'subject_id' => $asset->id]);
        $this->get($response->json('preview_url'))->assertOk()->assertHeader('Content-Type', 'image/png')->assertStreamedContent($png);
    }

    public function test_non_author_cannot_upload_exam_media(): void
    {
        $organization = $this->organization();
        $staff = $this->user('Ordinary staff');
        OrganizationMembership::create([
            'id' => (string) Str::ulid(),
            'organization_id' => $organization->id,
            'user_id' => $staff->id,
            'role_key' => 'staff',
            'permissions' => [],
            'status' => 'active',
        ]);
        $this->actingAs($staff)->withHeaders([
            'X-Organization-ID' => $organization->id,
            'X-Organization-Role' => 'staff',
        ])->post('/api/exams/assets', ['file' => UploadedFile::fake()->create('question.png', 1, 'image/png')])->assertForbidden();
    }
}
