<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Payment;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Deny matrix for the finance routes: unauthenticated, unrelated student,
 * and cross-tenant finance manager. Every denial must leave invoices and
 * payments unchanged.
 */
class FinanceRouteDenyMatrixTest extends TestCase
{
    use RefreshDatabase;

    private Organization $orgA;
    private Organization $orgB;
    private User $student;
    private User $financeB;
    private Invoice $invoiceA;
    private Payment $paymentA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->orgA = $this->organization('Finance matrix A');
        $this->orgB = $this->organization('Finance matrix B');

        $ownerA = $this->user('Finance owner A');
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $this->orgA->id, 'user_id' => $ownerA->id, 'role_key' => 'finance', 'permissions' => [], 'status' => 'active']);

        $this->student = $this->user('Unrelated student');
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $this->orgA->id, 'user_id' => $this->student->id, 'role_key' => 'student', 'permissions' => [], 'status' => 'active']);

        $this->financeB = $this->user('Finance manager B');
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $this->orgB->id, 'user_id' => $this->financeB->id, 'role_key' => 'finance', 'permissions' => [], 'status' => 'active']);

        $studentRecord = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $this->orgA->id, 'student_number' => 'MATRIX-A-1', 'first_name' => 'Matrix', 'last_name' => 'Student', 'registration_status' => 'active', 'approved_at' => now()]);
        $this->invoiceA = Invoice::create(['id' => (string) Str::ulid(), 'organization_id' => $this->orgA->id, 'student_id' => $studentRecord->id, 'number' => 'INV-MATRIX-A', 'title' => 'Tuition', 'amount_rial' => 100000, 'paid_rial' => 0, 'status' => 'unpaid', 'metadata' => []]);
        $this->paymentA = Payment::create(['id' => (string) Str::ulid(), 'organization_id' => $this->orgA->id, 'invoice_id' => $this->invoiceA->id, 'payer_id' => $ownerA->id, 'provider' => 'zibal', 'amount_rial' => 100000, 'currency' => 'IRR', 'status' => 'initiated', 'idempotency_key' => 'matrix-key-000001']);
    }

    public function test_every_finance_route_requires_authentication(): void
    {
        $this->postJson('/api/invoices', ['student_id' => $this->invoiceA->student_id, 'title' => 'X', 'amount_rial' => 1])->assertUnauthorized();
        $this->getJson('/api/invoices')->assertUnauthorized();
        $this->getJson('/api/invoices/'.$this->invoiceA->id)->assertUnauthorized();
        $this->getJson('/api/admin/payments')->assertUnauthorized();
        $this->postJson('/api/admin/payments/'.$this->paymentA->id.'/reconcile')->assertUnauthorized();
        $this->getJson('/api/payments/'.$this->paymentA->id.'/status')->assertUnauthorized();
        $this->assertSame(0, Invoice::where('organization_id', $this->orgA->id)->where('title', 'X')->count());
    }

    public function test_unrelated_student_cannot_mutate_or_read_other_finance_records(): void
    {
        $headers = ['X-Organization-ID' => $this->orgA->id, 'X-Organization-Role' => 'student'];

        $this->actingAs($this->student)->withHeaders($headers)->postJson('/api/invoices', ['student_id' => $this->invoiceA->student_id, 'title' => 'Forged', 'amount_rial' => 1])->assertForbidden();
        $this->actingAs($this->student)->withHeaders($headers)->getJson('/api/invoices/'.$this->invoiceA->id)->assertForbidden();
        $this->actingAs($this->student)->withHeaders($headers)->getJson('/api/admin/invoice-students')->assertForbidden();
        $this->actingAs($this->student)->withHeaders($headers)->getJson('/api/admin/payments')->assertForbidden();
        $this->actingAs($this->student)->withHeaders($headers)->postJson('/api/admin/payments/'.$this->paymentA->id.'/reconcile')->assertForbidden();
        $this->actingAs($this->student)->withHeaders($headers)
            ->withHeader('Idempotency-Key', 'matrix-attack-key-01')
            ->postJson('/api/payments/invoices/'.$this->invoiceA->id.'/checkout', ['provider' => 'zibal'])
            ->assertStatus(403);

        $this->assertSame(0, Invoice::where('title', 'Forged')->count());
        $this->assertSame('initiated', $this->paymentA->fresh()->status);
        $this->assertSame(1, Payment::where('invoice_id', $this->invoiceA->id)->count());
    }

    public function test_finance_manager_of_another_tenant_cannot_see_or_reconcile_this_tenant_records(): void
    {
        $headers = ['X-Organization-ID' => $this->orgB->id, 'X-Organization-Role' => 'finance'];

        $this->actingAs($this->financeB)->withHeaders($headers)->getJson('/api/invoices/'.$this->invoiceA->id)->assertNotFound();
        $this->actingAs($this->financeB)->withHeaders($headers)->getJson('/api/payments/'.$this->paymentA->id.'/status')->assertNotFound();
        $this->actingAs($this->financeB)->withHeaders($headers)->postJson('/api/admin/payments/'.$this->paymentA->id.'/reconcile')->assertNotFound();

        $this->assertSame('initiated', $this->paymentA->fresh()->status);
        $this->assertSame(0, $this->invoiceA->fresh()->paid_rial);
    }

    private function organization(string $name): Organization
    {
        return Organization::create(['id' => (string) Str::ulid(), 'name' => $name, 'slug' => Str::slug($name).'-'.Str::lower(Str::random(6)), 'type' => 'school', 'status' => 'active']);
    }

    private function user(string $name): User
    {
        return User::create(['id' => (string) Str::ulid(), 'name' => $name, 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
    }
}
