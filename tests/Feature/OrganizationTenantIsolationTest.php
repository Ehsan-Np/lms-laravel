<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Invoice;
use App\Models\Message;
use App\Models\Organization;
use App\Models\OrganizationIntegration;
use App\Models\OrganizationMembership;
use App\Models\Payment;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class OrganizationTenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    private function organization(string $name, string $status = 'active'): Organization
    {
        return Organization::create([
            'id' => (string) Str::ulid(),
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(8)),
            'type' => 'school',
            'status' => $status,
        ]);
    }

    private function user(string $name, string $status = 'active', bool $platformAdmin = false): User
    {
        return User::create([
            'id' => (string) Str::ulid(),
            'name' => $name,
            'password' => 'long-test-password',
            'status' => $status,
            'is_platform_admin' => $platformAdmin,
            'password_change_required' => false,
        ]);
    }

    private function membership(Organization $organization, User $user, string $role, array $overrides = []): OrganizationMembership
    {
        return OrganizationMembership::create(array_merge([
            'id' => (string) Str::ulid(),
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'role_key' => $role,
            'permissions' => [],
            'status' => 'active',
        ], $overrides));
    }

    public function test_membership_and_role_are_scoped_to_the_selected_organization(): void
    {
        $first = $this->organization('Tenant One');
        $second = $this->organization('Tenant Two');
        $user = $this->user('Multi-tenant user');
        $this->membership($first, $user, 'teacher');
        $this->membership($second, $user, 'guardian');

        $this->actingAs($user)->withHeaders([
            'X-Organization-ID' => $first->id,
            'X-Organization-Role' => 'guardian',
        ])->getJson('/api/auth/me')->assertForbidden();

        $this->actingAs($user)->withHeaders([
            'X-Organization-ID' => $second->id,
            'X-Organization-Role' => 'guardian',
        ])->getJson('/api/auth/me')->assertOk();

        $outsider = $this->organization('Tenant Three');
        $this->actingAs($user)->withHeaders([
            'X-Organization-ID' => $outsider->id,
            'X-Organization-Role' => 'teacher',
        ])->getJson('/api/auth/me')->assertForbidden();
    }

    public function test_multiple_roles_require_explicit_selection_and_invalid_role_is_rejected(): void
    {
        $organization = $this->organization('Role selection tenant');
        $user = $this->user('Role selection user');
        $this->membership($organization, $user, 'teacher');
        $this->membership($organization, $user, 'staff');

        $headers = ['X-Organization-ID' => $organization->id];
        $this->actingAs($user)->withHeaders($headers)->getJson('/api/auth/me')
            ->assertStatus(409)
            ->assertJsonPath('code', 'role_selection_required')
            ->assertJsonPath('roles', ['staff', 'teacher']);

        $this->actingAs($user)->withHeaders($headers + ['X-Organization-Role' => 'guardian'])
            ->getJson('/api/auth/me')->assertForbidden();

        $this->actingAs($user)->withHeaders($headers + ['X-Organization-Role' => 'teacher'])
            ->getJson('/api/auth/me')->assertOk();
    }

    public function test_suspended_or_out_of_date_memberships_and_suspended_organizations_are_denied(): void
    {
        $organization = $this->organization('Membership dates tenant');
        $futureUser = $this->user('Future member');
        $this->membership($organization, $futureUser, 'teacher', ['starts_at' => now()->addDay()]);
        $this->actingAs($futureUser)->withHeaders(['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'teacher'])
            ->getJson('/api/auth/me')->assertForbidden();

        $revokedUser = $this->user('Revoked member');
        $this->membership($organization, $revokedUser, 'teacher', ['status' => 'revoked']);
        $this->actingAs($revokedUser)->withHeaders(['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'teacher'])
            ->getJson('/api/auth/me')->assertForbidden();

        $suspendedOrganization = $this->organization('Suspended tenant', 'suspended');
        $activeUser = $this->user('Active member of suspended tenant');
        $this->membership($suspendedOrganization, $activeUser, 'teacher');
        $this->actingAs($activeUser)->withHeaders(['X-Organization-ID' => $suspendedOrganization->id, 'X-Organization-Role' => 'teacher'])
            ->getJson('/api/auth/me')->assertNotFound();
    }

    public function test_suspended_account_cannot_use_existing_tenant_or_platform_admin_sessions(): void
    {
        $organization = $this->organization('Suspended user tenant');
        $user = $this->user('Suspended tenant user', 'suspended');
        $this->membership($organization, $user, 'teacher');
        $this->actingAs($user)->withHeaders(['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'teacher'])
            ->getJson('/api/auth/me')->assertForbidden();

        $platformAdmin = $this->user('Suspended platform admin', 'suspended', true);
        $this->actingAs($platformAdmin)->getJson('/api/platform/organizations')->assertForbidden();
    }

    public function test_payment_idempotency_keys_are_isolated_per_organization(): void
    {
        $first = $this->organization('Payment tenant one');
        $second = $this->organization('Payment tenant two');
        $payer = $this->user('Shared cross-tenant payer');
        $payments = [];

        foreach ([[$first, 'FIRST'], [$second, 'SECOND']] as [$organization, $prefix]) {
            $student = Student::create([
                'id' => (string) Str::ulid(),
                'organization_id' => $organization->id,
                'student_number' => $prefix.'-STUDENT',
                'first_name' => $prefix,
                'last_name' => 'Learner',
                'registration_status' => 'active',
            ]);
            $invoice = Invoice::create([
                'id' => (string) Str::ulid(),
                'organization_id' => $organization->id,
                'student_id' => $student->id,
                'number' => $prefix.'-INVOICE',
                'title' => 'Tuition',
                'amount_rial' => 10000,
                'paid_rial' => 0,
                'status' => 'unpaid',
            ]);
            $payments[] = Payment::create([
                'id' => (string) Str::ulid(),
                'organization_id' => $organization->id,
                'invoice_id' => $invoice->id,
                'payer_id' => $payer->id,
                'provider' => 'zibal',
                'amount_rial' => 10000,
                'currency' => 'IRR',
                'status' => 'initiated',
                'idempotency_key' => 'shared-key-tenant-test',
            ]);
        }

        $this->assertCount(2, $payments);
        $this->assertDatabaseCount('payments', 2);
        $this->assertDatabaseHas('payments', ['organization_id' => $first->id, 'idempotency_key' => 'shared-key-tenant-test']);
        $this->assertDatabaseHas('payments', ['organization_id' => $second->id, 'idempotency_key' => 'shared-key-tenant-test']);
    }

    public function test_foreign_tenant_student_and_invoice_ids_are_not_resolvable(): void
    {
        $first = $this->organization('Private records tenant');
        $second = $this->organization('Active records tenant');
        $manager = $this->user('Cross tenant manager');
        $this->membership($first, $manager, 'school_manager');
        $this->membership($second, $manager, 'school_manager');

        $student = Student::create([
            'id' => (string) Str::ulid(),
            'organization_id' => $first->id,
            'student_number' => 'PRIVATE-'.Str::upper(Str::random(5)),
            'first_name' => 'Private',
            'last_name' => 'Learner',
            'registration_status' => 'active',
        ]);
        $invoice = Invoice::create([
            'id' => (string) Str::ulid(),
            'organization_id' => $first->id,
            'student_id' => $student->id,
            'number' => 'PRIVATE-INV-'.Str::upper(Str::random(5)),
            'title' => 'Private invoice',
            'amount_rial' => 25000,
            'paid_rial' => 0,
            'status' => 'unpaid',
        ]);

        $headers = ['X-Organization-ID' => $second->id, 'X-Organization-Role' => 'school_manager'];
        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/students/'.$student->id)->assertNotFound();
        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/invoices/'.$invoice->id)->assertNotFound();
    }

    public function test_suspended_organization_webhook_is_rejected_even_with_a_valid_secret(): void
    {
        $organization = $this->organization('Suspended webhook tenant', 'suspended');
        OrganizationIntegration::create([
            'id' => (string) Str::ulid(),
            'organization_id' => $organization->id,
            'provider' => 'bot_telegram',
            'credentials' => ['webhook_secret' => 'valid-test-webhook-secret'],
            'enabled' => true,
        ]);

        $this->postJson('/api/bots/webhook/'.$organization->id.'/telegram', [], [
            'X-Bot-Webhook-Secret' => 'valid-test-webhook-secret',
        ])->assertNotFound();
    }

    public function test_tenant_scoped_payment_and_conversation_routes_hide_foreign_records(): void
    {
        $source = $this->organization('Private source tenant');
        $selected = $this->organization('Selected tenant');
        $manager = $this->user('Cross-tenant manager');
        $this->membership($source, $manager, 'school_manager');
        $this->membership($selected, $manager, 'school_manager');

        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $source->id, 'student_number' => 'SRC-'.Str::upper(Str::random(5)), 'first_name' => 'Private', 'last_name' => 'Student', 'registration_status' => 'active']);
        $invoice = Invoice::create(['id' => (string) Str::ulid(), 'organization_id' => $source->id, 'student_id' => $student->id, 'number' => 'SRC-INV-'.Str::upper(Str::random(5)), 'title' => 'Private invoice', 'amount_rial' => 25000, 'paid_rial' => 0, 'status' => 'unpaid']);
        $payment = Payment::create(['id' => (string) Str::ulid(), 'organization_id' => $source->id, 'invoice_id' => $invoice->id, 'payer_id' => $manager->id, 'provider' => 'zibal', 'amount_rial' => 25000, 'currency' => 'IRR', 'status' => 'initiated', 'idempotency_key' => 'cross-tenant-payment-key']);

        $conversation = Conversation::create(['id' => (string) Str::ulid(), 'organization_id' => $source->id, 'type' => 'group', 'title' => 'Private conversation', 'created_by' => $manager->id]);
        $conversation->members()->attach($manager->id, ['member_role' => 'owner']);
        $message = Message::create(['id' => (string) Str::ulid(), 'conversation_id' => $conversation->id, 'sender_id' => $manager->id, 'body' => 'Tenant-private message', 'attachments' => [], 'status' => 'sent']);
        $headers = ['X-Organization-ID' => $selected->id, 'X-Organization-Role' => 'school_manager'];
        OrganizationIntegration::create(['id' => (string) Str::ulid(), 'organization_id' => $selected->id, 'provider' => 'payment_zibal', 'credentials' => ['merchant' => 'selected-tenant-merchant'], 'enabled' => true]);

        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/payments/'.$payment->id.'/status')->assertNotFound();
        $this->actingAs($manager)->withHeaders($headers)->postJson('/api/admin/payments/'.$payment->id.'/reconcile')->assertNotFound();
        $this->actingAs($manager)->withHeaders($headers)->withHeader('Idempotency-Key', 'foreign-tenant-checkout')->postJson('/api/payments/invoices/'.$invoice->id.'/checkout', ['provider' => 'zibal'])->assertNotFound();
        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/admin/payments')->assertOk()->assertJsonPath('total', 0);
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'organization_id' => $source->id, 'status' => 'initiated']);
        $this->assertDatabaseHas('invoices', ['id' => $invoice->id, 'organization_id' => $source->id, 'paid_rial' => 0]);
        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/conversations/'.$conversation->id.'/messages')->assertNotFound();
        $this->actingAs($manager)->withHeaders($headers)->postJson('/api/conversations/'.$conversation->id.'/messages', ['body' => 'Cross-tenant write'])->assertNotFound();
        $this->actingAs($manager)->withHeaders($headers)->postJson('/api/conversations/'.$conversation->id.'/members', ['participant_ids' => [$manager->id]])->assertNotFound();
        $this->actingAs($manager)->withHeaders($headers)->deleteJson('/api/conversations/'.$conversation->id.'/members/'.$manager->id)->assertNotFound();
        $this->actingAs($manager)->withHeaders($headers)->patchJson('/api/conversations/'.$conversation->id.'/lock', ['locked' => true])->assertNotFound();
        $this->actingAs($manager)->withHeaders($headers)->patchJson('/api/messages/'.$message->id, ['body' => 'Cross-tenant edit'])->assertNotFound();
        $this->actingAs($manager)->withHeaders($headers)->deleteJson('/api/messages/'.$message->id)->assertNotFound();
        $this->actingAs($manager)->withHeaders($headers)->postJson('/api/messages/'.$message->id.'/report', ['reason' => 'This should not resolve across tenants'])->assertNotFound();
        $this->assertDatabaseHas('conversations', ['id' => $conversation->id, 'organization_id' => $source->id, 'is_locked' => false]);
        $this->assertDatabaseHas('messages', ['id' => $message->id, 'body' => 'Tenant-private message']);
    }

    public function test_student_number_login_checks_password_against_each_matching_tenant_account_without_leaking_unmatched_contexts(): void
    {
        $first = $this->organization('Duplicate student number first school');
        $second = $this->organization('Duplicate student number second school');
        $firstUser = User::create(['id' => (string) Str::ulid(), 'name' => 'First student', 'password' => 'first-account-secret', 'status' => 'active', 'password_change_required' => false]);
        $secondUser = User::create(['id' => (string) Str::ulid(), 'name' => 'Second student', 'password' => 'second-account-secret', 'status' => 'active', 'password_change_required' => false]);
        foreach ([[$first, $firstUser], [$second, $secondUser]] as [$organization,$account]) {
            Student::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $account->id, 'student_number' => 'DUPLICATE-STUDENT-42', 'first_name' => $account->name, 'last_name' => 'Learner', 'registration_status' => 'active']);
        }

        $this->postJson('/api/auth/login', ['identifier' => 'DUPLICATE-STUDENT-42', 'password' => 'second-account-secret'])
            ->assertOk()
            ->assertJsonPath('user.id', $secondUser->id)
            ->assertJsonCount(1, 'contexts')
            ->assertJsonPath('contexts.0.organization_id', $second->id);
    }
}
