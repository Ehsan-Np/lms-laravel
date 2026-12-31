<?php

namespace Tests\Feature;

use App\Models\BotConnection;
use App\Models\Conversation;
use App\Models\Family;
use App\Models\FamilyGuardian;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\OrganizationIntegration;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class GuardianRevocationAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_guardian_cannot_access_another_familys_student_conversation(): void
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Conversation access school', 'slug' => 'conversation-access-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $guardian = User::create(['id' => (string) Str::ulid(), 'name' => 'Guardian', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        $staff = User::create(['id' => (string) Str::ulid(), 'name' => 'Staff', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $guardian->id, 'role_key' => 'guardian', 'permissions' => [], 'status' => 'active']);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $staff->id, 'role_key' => 'school_manager', 'permissions' => [], 'status' => 'active']);
        $guardianFamily = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $guardian->id, 'title' => 'Guardian family', 'registration_status' => 'approved']);
        FamilyGuardian::create(['id' => (string) Str::ulid(), 'family_id' => $guardianFamily->id, 'user_id' => $guardian->id, 'name' => 'Guardian', 'relationship' => 'parent', 'is_primary' => true, 'is_deceased' => false, 'can_pay' => true, 'can_view_financials' => true, 'verification_status' => 'otp_verified']);
        $otherFamily = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $staff->id, 'title' => 'Other family', 'registration_status' => 'approved']);
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'family_id' => $otherFamily->id, 'student_number' => 'OTHER-FAMILY-1', 'first_name' => 'Other', 'last_name' => 'Student', 'registration_status' => 'active']);
        $conversation = Conversation::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'type' => 'student_support', 'title' => 'Student support', 'student_id' => $student->id, 'created_by' => $staff->id]);
        $conversation->members()->attach($guardian->id, ['member_role' => 'member']);
        $conversation->members()->attach($staff->id, ['member_role' => 'owner']);
        BotConnection::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $guardian->id, 'platform' => 'telegram', 'external_chat_id' => 'active-chat', 'status' => 'active', 'connected_at' => now()]);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'guardian'];
        $this->actingAs($guardian)->withHeaders($headers)->getJson('/api/conversations')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($guardian)->withHeaders($headers)->getJson('/api/conversations/'.$conversation->id.'/messages')->assertForbidden();
    }

    public function test_deceased_guardian_cannot_read_student_or_financial_records_or_pay(): void
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Family access school', 'slug' => 'family-access-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $guardian = User::create(['id' => (string) Str::ulid(), 'name' => 'Former guardian', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $guardian->id, 'role_key' => 'guardian', 'permissions' => [], 'status' => 'active']);
        $family = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $guardian->id, 'title' => 'Family', 'registration_status' => 'approved']);
        FamilyGuardian::create(['id' => (string) Str::ulid(), 'family_id' => $family->id, 'user_id' => $guardian->id, 'name' => 'Former guardian', 'relationship' => 'parent', 'is_primary' => true, 'is_deceased' => true, 'can_pay' => true, 'can_view_financials' => true, 'verification_status' => 'otp_verified']);
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'family_id' => $family->id, 'student_number' => 'REVOCATION-1', 'first_name' => 'Student', 'last_name' => 'One', 'registration_status' => 'active']);
        $invoice = Invoice::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'student_id' => $student->id, 'number' => 'INV-REVOCATION-1', 'title' => 'Tuition', 'amount_rial' => 100000, 'paid_rial' => 0, 'status' => 'unpaid']);
        OrganizationIntegration::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'provider' => 'payment_zibal', 'credentials' => ['merchant' => 'test-merchant'], 'enabled' => true]);
        $headers = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'guardian', 'Idempotency-Key' => 'revoked-guardian-payment-key'];
        $this->actingAs($guardian)->withHeaders($headers)->getJson('/api/students/'.$student->id)->assertForbidden();
        $this->actingAs($guardian)->withHeaders($headers)->getJson('/api/invoices/'.$invoice->id)->assertForbidden();
        $this->actingAs($guardian)->withHeaders($headers)->postJson('/api/payments/invoices/'.$invoice->id.'/checkout', ['provider' => 'zibal'])->assertForbidden();
        $this->actingAs($guardian)->withHeaders($headers)->getJson('/api/calendar')->assertForbidden();
        $this->actingAs($guardian)->withHeaders($headers)->getJson('/api/courses')->assertForbidden();
        $this->actingAs($guardian)->withHeaders($headers)->getJson('/api/exams')->assertForbidden();
        $this->assertDatabaseCount('payments', 0);
    }
}
