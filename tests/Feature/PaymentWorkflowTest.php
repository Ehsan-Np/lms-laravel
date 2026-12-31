<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Organization;
use App\Models\OrganizationIntegration;
use App\Models\OrganizationMembership;
use App\Models\Payment;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class PaymentWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function paymentContext(string $provider = 'zibal', int $amount = 250000): array
    {
        $organization = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Payment workflow school', 'slug' => 'payment-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
        $manager = User::create(['id' => (string) Str::ulid(), 'name' => 'Finance manager', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        $outsider = User::create(['id' => (string) Str::ulid(), 'name' => 'Unrelated user', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $manager->id, 'role_key' => 'school_manager', 'permissions' => [], 'status' => 'active']);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $outsider->id, 'role_key' => 'student', 'permissions' => [], 'status' => 'active']);
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'student_number' => 'PAY-'.Str::upper(Str::random(8)), 'first_name' => 'Learner', 'last_name' => 'One', 'registration_status' => 'active']);
        $invoice = Invoice::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'student_id' => $student->id, 'number' => 'INV-PAY-'.Str::upper(Str::random(8)), 'title' => 'Tuition fee', 'amount_rial' => $amount, 'paid_rial' => 0, 'status' => 'unpaid']);
        $credentials = $provider === 'zibal' ? ['merchant' => 'test-merchant'] : ['merchant_id' => 'test-merchant'];
        OrganizationIntegration::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'provider' => 'payment_'.$provider, 'credentials' => $credentials, 'enabled' => true]);

        return [$organization, $manager, $outsider, $student, $invoice, ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'school_manager']];
    }

    public function test_zibal_checkout_settles_only_after_server_verification_and_callback_replay_is_idempotent(): void
    {
        [$organization,$manager,,,$invoice,$headers] = $this->paymentContext('zibal', 250000);
        Http::fakeSequence()
            ->push(['result' => 100, 'trackId' => 'ZB-TRACK-700'], 200)
            ->push(['result' => 100, 'amount' => 250000, 'refNumber' => 'ZB-REF-900', 'cardNumber' => '6037-****-1234'], 200);

        $checkout = $this->actingAs($manager)->withHeaders($headers)->withHeader('Idempotency-Key', 'zibal-checkout-key-001')
            ->postJson('/api/payments/invoices/'.$invoice->id.'/checkout', ['provider' => 'zibal'])
            ->assertOk()->assertJsonPath('status', 'pending')->assertJsonPath('redirect_url', 'https://gateway.zibal.ir/start/ZB-TRACK-700');
        $paymentId = $checkout->json('payment_id');
        $this->assertDatabaseHas('payments', ['id' => $paymentId, 'organization_id' => $organization->id, 'invoice_id' => $invoice->id, 'status' => 'pending', 'gateway_track_id' => 'ZB-TRACK-700', 'amount_rial' => 250000]);
        $this->assertDatabaseHas('invoices', ['id' => $invoice->id, 'status' => 'processing', 'paid_rial' => 0]);

        $this->get('/api/payments/zibal/'.$paymentId.'/callback?trackId=ZB-TRACK-700')->assertRedirect('/?payment=success&payment_id='.$paymentId);
        $this->assertDatabaseHas('payments', ['id' => $paymentId, 'status' => 'paid', 'gateway_reference' => 'ZB-REF-900', 'card_masked' => '6037-****-1234']);
        $this->assertDatabaseHas('invoices', ['id' => $invoice->id, 'status' => 'paid', 'paid_rial' => 250000]);
        $this->get('/api/payments/zibal/'.$paymentId.'/callback?trackId=ZB-TRACK-700')->assertRedirect('/?payment=success&payment_id='.$paymentId);
        $this->assertDatabaseCount('payments', 1);
        Http::assertSentCount(2);
    }

    public function test_public_callback_uses_the_payment_tenants_gateway_credentials_and_only_settles_its_invoice(): void
    {
        [$orgA,$payerA,,,$invoiceA] = $this->paymentContext('zibal', 250000);
        [$orgB,,,,$invoiceB] = $this->paymentContext('zibal', 250000);
        OrganizationIntegration::where('organization_id', $orgA->id)->where('provider', 'payment_zibal')->firstOrFail()->update(['credentials' => ['merchant' => 'tenant-a-merchant']]);
        OrganizationIntegration::where('organization_id', $orgB->id)->where('provider', 'payment_zibal')->firstOrFail()->update(['credentials' => ['merchant' => 'tenant-b-merchant']]);
        $paymentA = Payment::create(['id' => (string) Str::ulid(), 'organization_id' => $orgA->id, 'invoice_id' => $invoiceA->id, 'payer_id' => $payerA->id, 'provider' => 'zibal', 'amount_rial' => 250000, 'currency' => 'IRR', 'status' => 'pending', 'idempotency_key' => 'tenant-a-callback', 'gateway_track_id' => 'TENANT-A-TRACK']);
        $paymentB = Payment::create(['id' => (string) Str::ulid(), 'organization_id' => $orgB->id, 'invoice_id' => $invoiceB->id, 'payer_id' => $payerA->id, 'provider' => 'zibal', 'amount_rial' => 250000, 'currency' => 'IRR', 'status' => 'pending', 'idempotency_key' => 'tenant-b-callback', 'gateway_track_id' => 'TENANT-B-TRACK']);
        Http::fake(function ($request) {
            if (($request->data()['merchant'] ?? null) !== 'tenant-a-merchant') {
                return Http::response(['result' => 0, 'message' => 'wrong tenant merchant'], 200);
            }

            return Http::response(['result' => 100, 'amount' => 250000, 'refNumber' => 'TENANT-A-REF'], 200);
        });

        $this->get('/api/payments/zibal/'.$paymentA->id.'/callback?trackId=TENANT-A-TRACK')->assertRedirect('/?payment=success&payment_id='.$paymentA->id);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/verify') && ($request->data()['merchant'] ?? null) === 'tenant-a-merchant' && ($request->data()['trackId'] ?? null) === 'TENANT-A-TRACK');
        $this->assertDatabaseHas('payments', ['id' => $paymentA->id, 'organization_id' => $orgA->id, 'status' => 'paid', 'gateway_reference' => 'TENANT-A-REF']);
        $this->assertDatabaseHas('invoices', ['id' => $invoiceA->id, 'organization_id' => $orgA->id, 'status' => 'paid', 'paid_rial' => 250000]);
        $this->assertDatabaseHas('payments', ['id' => $paymentB->id, 'organization_id' => $orgB->id, 'status' => 'pending']);
        $this->assertDatabaseHas('invoices', ['id' => $invoiceB->id, 'organization_id' => $orgB->id, 'status' => 'unpaid', 'paid_rial' => 0]);
    }

    public function test_zarinpal_checkout_uses_authority_and_settles_after_verify(): void
    {
        [, $manager,,,$invoice,$headers] = $this->paymentContext('zarinpal', 410000);
        Http::fakeSequence()
            ->push(['data' => ['code' => 100, 'authority' => 'A00000000000000000000000000123456789'], 'errors' => []], 200)
            ->push(['data' => ['code' => 100, 'ref_id' => 987654321, 'card_pan' => '6219-****-0001'], 'errors' => []], 200);
        $checkout = $this->actingAs($manager)->withHeaders($headers)->withHeader('Idempotency-Key', 'zarinpal-checkout-key-001')
            ->postJson('/api/payments/invoices/'.$invoice->id.'/checkout', ['provider' => 'zarinpal'])
            ->assertOk()->assertJsonPath('status', 'pending')->assertJsonPath('redirect_url', 'https://www.zarinpal.com/pg/StartPay/A00000000000000000000000000123456789');
        $paymentId = $checkout->json('payment_id');
        $this->get('/api/payments/zarinpal/'.$paymentId.'/callback?Status=OK&Authority=A00000000000000000000000000123456789')
            ->assertRedirect('/?payment=success&payment_id='.$paymentId);
        $this->assertDatabaseHas('payments', ['id' => $paymentId, 'status' => 'paid', 'gateway_reference' => '987654321', 'card_masked' => '6219-****-0001']);
        $this->assertDatabaseHas('invoices', ['id' => $invoice->id, 'status' => 'paid', 'paid_rial' => 410000]);
        Http::assertSentCount(2);
    }

    public function test_forged_callback_and_wrong_provider_track_never_change_the_ledger(): void
    {
        [, $manager,,,$invoice,$headers] = $this->paymentContext('zibal', 90000);
        Http::fakeSequence()->push(['result' => 100, 'trackId' => 'REAL-TRACK'], 200);
        $checkout = $this->actingAs($manager)->withHeaders($headers)->withHeader('Idempotency-Key', 'zibal-forgery-key-001')
            ->postJson('/api/payments/invoices/'.$invoice->id.'/checkout', ['provider' => 'zibal'])->assertOk();
        $paymentId = $checkout->json('payment_id');
        $this->get('/api/payments/zibal/'.$paymentId.'/callback?trackId=FORGED-TRACK')->assertRedirect('/?payment=verification_failed&payment_id='.$paymentId);
        $this->assertDatabaseHas('payments', ['id' => $paymentId, 'status' => 'pending', 'gateway_track_id' => 'REAL-TRACK']);
        $this->assertDatabaseHas('invoices', ['id' => $invoice->id, 'status' => 'processing', 'paid_rial' => 0]);
        Http::assertSentCount(1);
    }

    public function test_ambiguous_gateway_timeout_is_locked_for_reconciliation_and_idempotency_prevents_a_second_charge(): void
    {
        [, $manager,,,$invoice,$headers] = $this->paymentContext('zibal', 130000);
        Http::fake(['*' => function () {
            throw new ConnectionException('gateway timed out');
        }]);
        $this->actingAs($manager)->withHeaders($headers)->withHeader('Idempotency-Key', 'zibal-timeout-key-001')
            ->postJson('/api/payments/invoices/'.$invoice->id.'/checkout', ['provider' => 'zibal'])
            ->assertStatus(502)->assertJsonPath('code', 'payment_reconciliation_required');
        $payment = Payment::firstOrFail();
        $this->assertSame('verification_failed', $payment->status);
        $this->assertDatabaseHas('invoices', ['id' => $invoice->id, 'status' => 'processing', 'paid_rial' => 0]);
        $this->actingAs($manager)->withHeaders($headers)->withHeader('Idempotency-Key', 'zibal-timeout-key-002')
            ->postJson('/api/payments/invoices/'.$invoice->id.'/checkout', ['provider' => 'zibal'])
            ->assertConflict()->assertJsonPath('code', 'payment_reconciliation_required');
        $this->actingAs($manager)->withHeaders($headers)->postJson('/api/admin/payments/'.$payment->id.'/reconcile')
            ->assertConflict()->assertJsonPath('status', 'reconciliation_required');
        $this->assertDatabaseCount('payments', 1);
        Http::assertSentCount(0);
    }

    public function test_idempotent_retry_reuses_existing_pending_payment_and_does_not_repeat_gateway_request(): void
    {
        [, $manager,,,$invoice,$headers] = $this->paymentContext('zibal', 64000);
        Http::fakeSequence()->push(['result' => 100, 'trackId' => 'IDEMPOTENT-TRACK'], 200);
        $first = $this->actingAs($manager)->withHeaders($headers)->withHeader('Idempotency-Key', 'zibal-reuse-key-001')
            ->postJson('/api/payments/invoices/'.$invoice->id.'/checkout', ['provider' => 'zibal'])->assertOk();
        $second = $this->actingAs($manager)->withHeaders($headers)->withHeader('Idempotency-Key', 'zibal-reuse-key-001')
            ->postJson('/api/payments/invoices/'.$invoice->id.'/checkout', ['provider' => 'zibal'])
            ->assertOk()->assertJsonPath('reused', true)->assertJsonPath('payment_id', $first->json('payment_id'));
        $this->assertDatabaseCount('payments', 1);
        Http::assertSentCount(1);
    }

    public function test_invoice_and_payment_reads_reject_cross_tenant_student_links(): void
    {
        [$orgA,$managerA,,,$invoiceA,$headersA] = $this->paymentContext('zibal', 100000);
        [$orgB] = $this->paymentContext('zibal', 150000);
        $foreignInvoice = Invoice::where('organization_id', $orgB->id)->firstOrFail();
        $mislinkedInvoice = Invoice::create(['id' => (string) Str::ulid(), 'organization_id' => $orgA->id, 'student_id' => $foreignInvoice->student_id, 'number' => 'MISLINKED-'.Str::upper(Str::random(8)), 'title' => 'Foreign student invoice', 'amount_rial' => 150000, 'paid_rial' => 0, 'status' => 'unpaid']);
        $foreignPaymentForLocalInvoice = Payment::create(['id' => (string) Str::ulid(), 'organization_id' => $orgB->id, 'invoice_id' => $invoiceA->id, 'payer_id' => $managerA->id, 'provider' => 'zibal', 'amount_rial' => 100000, 'currency' => 'IRR', 'status' => 'paid', 'gateway_reference' => 'FOREIGN-TENANT-SECRET', 'idempotency_key' => 'foreign-payment-local-invoice-'.Str::lower(Str::random(6))]);
        $payment = Payment::create(['id' => (string) Str::ulid(), 'organization_id' => $orgA->id, 'invoice_id' => $mislinkedInvoice->id, 'payer_id' => $managerA->id, 'provider' => 'zibal', 'amount_rial' => 150000, 'currency' => 'IRR', 'status' => 'pending', 'idempotency_key' => 'mislinked-payment-'.Str::lower(Str::random(8)), 'gateway_track_id' => 'FOREIGN-TRACK']);
        $this->actingAs($managerA)->withHeaders($headersA)->getJson('/api/invoices')->assertOk()->assertJsonMissing(['id' => $mislinkedInvoice->id])->assertJsonMissing(['number' => $mislinkedInvoice->number]);
        $this->actingAs($managerA)->withHeaders($headersA)->getJson('/api/invoices/'.$invoiceA->id)->assertOk()->assertJsonMissing(['gateway_reference' => 'FOREIGN-TENANT-SECRET'])->assertJsonMissing(['id' => $foreignPaymentForLocalInvoice->id]);
        $this->actingAs($managerA)->withHeaders($headersA)->getJson('/api/invoices/'.$mislinkedInvoice->id)->assertNotFound();
        $this->actingAs($managerA)->withHeaders($headersA)->withHeader('Idempotency-Key', 'mislinked-invoice-checkout-001')->postJson('/api/payments/invoices/'.$mislinkedInvoice->id.'/checkout', ['provider' => 'zibal'])->assertNotFound();
        $this->actingAs($managerA)->withHeaders($headersA)->getJson('/api/payments/'.$payment->id.'/status')->assertNotFound();
        $this->actingAs($managerA)->withHeaders($headersA)->getJson('/api/admin/payments')->assertOk()->assertJsonMissing(['id' => $payment->id])->assertJsonMissing(['invoice_title' => 'Foreign student invoice']);
        Http::fake();
        $this->actingAs($managerA)->withHeaders($headersA)->postJson('/api/admin/payments/'.$payment->id.'/reconcile')->assertNotFound();
        $this->get('/api/payments/zibal/'.$payment->id.'/callback?trackId=FOREIGN-TRACK')->assertNotFound();
        Http::assertSentCount(0);
        $this->actingAs($managerA)->withHeaders($headersA)->getJson('/api/reports/finance')->assertOk()->assertJsonPath('summary.invoices', 1)->assertJsonMissing(['number' => $mislinkedInvoice->number]);
        $this->assertDatabaseHas('invoices', ['id' => $mislinkedInvoice->id, 'organization_id' => $orgA->id, 'student_id' => $foreignInvoice->student_id, 'status' => 'unpaid']);
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'organization_id' => $orgA->id, 'status' => 'pending']);
    }

    public function test_payment_status_is_tenant_and_actor_scoped_and_admin_listing_never_returns_gateway_secrets(): void
    {
        [$organization,$manager,$outsider,,,$headers] = $this->paymentContext('zibal', 70000);
        $payment = Payment::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'invoice_id' => Invoice::where('organization_id', $organization->id)->value('id'), 'payer_id' => $manager->id, 'provider' => 'zibal', 'amount_rial' => 70000, 'currency' => 'IRR', 'status' => 'pending', 'idempotency_key' => 'status-payment-key-001', 'gateway_track_id' => 'SECRET-TRACK', 'gateway_reference' => 'SECRET-REF', 'gateway_payload' => ['secret' => 'private-payload']]);
        $this->actingAs($outsider)->withHeaders(['X-Organization-ID' => $organization->id, 'X-Organization-Role' => 'student'])->getJson('/api/payments/'.$payment->id.'/status')->assertForbidden();
        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/payments/'.$payment->id.'/status')->assertOk()->assertJsonPath('reference', null)->assertJsonMissing(['gateway_track_id' => 'SECRET-TRACK'])->assertJsonMissing(['gateway_payload' => ['secret' => 'private-payload']]);
        $listing = $this->actingAs($manager)->withHeaders($headers)->getJson('/api/admin/payments')->assertOk()->assertJsonMissing(['gateway_track_id' => 'SECRET-TRACK'])->assertJsonMissing(['gateway_reference' => 'SECRET-REF'])->assertJsonMissing(['gateway_payload' => ['secret' => 'private-payload']]);
        $this->assertSame($payment->id, $listing->json('data.0.id'));
        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/admin/payments?status=pending')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'pending');
        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/admin/payments?status=paid')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($manager)->withHeaders($headers)->getJson('/api/admin/payments?status=secret')->assertUnprocessable();
    }
}
