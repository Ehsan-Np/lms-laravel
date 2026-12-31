<?php

namespace Tests\Feature;

use App\Models\BotConnection;
use App\Models\Family;
use App\Models\FamilyGuardian;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class InvoiceDataPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name): User
    {
        return User::create(['id' => (string) Str::ulid(), 'name' => $name, 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
    }

    public function test_private_invoice_metadata_is_hidden_from_guardians_and_students_but_visible_to_finance(): void
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Invoice privacy school', 'slug' => 'invoice-privacy-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
        $guardian = $this->user('Guardian');
        $studentUser = $this->user('Student');
        $finance = $this->user('Finance');
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $guardian->id, 'role_key' => 'guardian', 'permissions' => [], 'status' => 'active']);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $studentUser->id, 'role_key' => 'student', 'permissions' => [], 'status' => 'active']);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $finance->id, 'role_key' => 'finance', 'permissions' => [], 'status' => 'active']);
        $family = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $guardian->id, 'title' => 'Privacy family', 'registration_status' => 'approved']);
        FamilyGuardian::create(['id' => (string) Str::ulid(), 'family_id' => $family->id, 'user_id' => $guardian->id, 'name' => 'Guardian', 'relationship' => 'parent', 'is_primary' => true, 'is_deceased' => false, 'can_view_financials' => true, 'verification_status' => 'otp_verified']);
        BotConnection::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $guardian->id, 'platform' => 'telegram', 'external_chat_id' => 'invoice-privacy-chat', 'status' => 'active', 'connected_at' => now()]);
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'family_id' => $family->id, 'user_id' => $studentUser->id, 'student_number' => 'INV-PRIVACY-1', 'first_name' => 'Student', 'last_name' => 'One', 'grade' => 'grade-7', 'registration_status' => 'active']);
        $invoice = Invoice::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'student_id' => $student->id, 'number' => 'INV-PRIVACY-1', 'title' => 'Tuition', 'amount_rial' => 100000, 'paid_rial' => 0, 'status' => 'unpaid', 'metadata' => ['internal_review' => 'Staff-only reconciliation note']]);

        $guardianHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'guardian'];
        $this->actingAs($guardian)->withHeaders($guardianHeaders)->getJson('/api/invoices')->assertOk()->assertJsonMissingPath('data.0.metadata')->assertJsonPath('data.0.title', 'Tuition');
        $this->actingAs($guardian)->withHeaders($guardianHeaders)->getJson('/api/invoices/'.$invoice->id)->assertOk()->assertJsonMissingPath('invoice.metadata')->assertJsonPath('invoice.title', 'Tuition');

        $studentHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'student'];
        $this->actingAs($studentUser)->withHeaders($studentHeaders)->getJson('/api/invoices')->assertOk()->assertJsonMissingPath('data.0.metadata');
        $this->actingAs($studentUser)->withHeaders($studentHeaders)->getJson('/api/invoices/'.$invoice->id)->assertOk()->assertJsonMissingPath('invoice.metadata');

        $financeHeaders = ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'finance'];
        $this->actingAs($finance)->withHeaders($financeHeaders)->getJson('/api/invoices')->assertOk()->assertJsonPath('data.0.metadata.internal_review', 'Staff-only reconciliation note');
        $this->actingAs($finance)->withHeaders($financeHeaders)->getJson('/api/invoices/'.$invoice->id)->assertOk()->assertJsonPath('invoice.metadata.internal_review', 'Staff-only reconciliation note');
    }
}
