<?php

namespace Tests\Feature;

use App\Models\BotConnection;
use App\Models\Family;
use App\Models\FamilyGuardian;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class NutritionOrderingTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name): User
    {
        return User::create(['id' => (string) Str::ulid(), 'name' => $name, 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
    }

    private function organization(): Organization
    {
        return Organization::create(['id' => (string) Str::ulid(), 'name' => 'Nutrition school', 'slug' => 'nutrition-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
    }

    private function membership(Organization $organization, User $user, string $role): void
    {
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $user->id, 'role_key' => $role, 'permissions' => [], 'status' => 'active']);
    }

    private function familyStudent(Organization $organization, User $creator, User $guardian, string $number): Student
    {
        $family = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'created_by' => $creator->id, 'title' => 'Nutrition family '.$number, 'registration_status' => 'approved']);
        FamilyGuardian::create(['id' => (string) Str::ulid(), 'family_id' => $family->id, 'user_id' => $guardian->id, 'name' => $guardian->name, 'relationship' => 'parent', 'is_primary' => true, 'is_deceased' => false, 'verification_status' => 'otp_verified']);
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'family_id' => $family->id, 'student_number' => $number, 'first_name' => 'Nutrition', 'last_name' => $number, 'grade' => 'grade-7', 'registration_status' => 'active']);
        BotConnection::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'user_id' => $guardian->id, 'platform' => 'telegram', 'external_chat_id' => 'nutrition-'.$number, 'status' => 'active', 'connected_at' => now()]);

        return $student;
    }

    private function headers(Organization $organization, string $role): array
    {
        return ['X-Organization-ID' => $organization->id, 'X-Organization-Role' => $role];
    }

    public function test_reservations_enforce_family_scope_cutoff_capacity_and_audited_cancellation(): void
    {
        $organization = $this->organization();
        $manager = $this->user('Nutrition manager');
        $guardian = $this->user('Nutrition guardian');
        $unrelatedGuardian = $this->user('Unrelated nutrition guardian');
        $this->membership($organization, $manager, 'school_manager');
        $this->membership($organization, $guardian, 'guardian');
        $this->membership($organization, $unrelatedGuardian, 'guardian');
        $student = $this->familyStudent($organization, $manager, $guardian, 'NUT-1');
        $secondStudent = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'family_id' => $student->family_id, 'student_number' => 'NUT-2', 'first_name' => 'Nutrition', 'last_name' => 'NUT-2', 'grade' => 'grade-7', 'registration_status' => 'active']);
        $foreignStudent = $this->familyStudent($organization, $manager, $unrelatedGuardian, 'NUT-3');
        $managerHeaders = $this->headers($organization, 'school_manager');
        $guardianHeaders = $this->headers($organization, 'guardian');
        $service = now()->addHours(4);
        $cutoff = now()->addHours(2);

        $created = $this->actingAs($manager)->withHeaders($managerHeaders)->postJson('/api/admin/nutrition/menus', [
            'title' => 'وعدهٔ روزانه', 'description' => 'منوی آزمایشی بدون اطلاعات سلامت',
            'service_at' => $service->toDateTimeString(), 'order_closes_at' => $cutoff->toDateTimeString(), 'capacity' => 1,
        ])->assertCreated()->assertJsonPath('menu.status', 'draft');
        $menuId = $created->json('menu.id');
        $this->actingAs($manager)->withHeaders($managerHeaders)->patchJson('/api/admin/nutrition/menus/'.$menuId, ['title' => 'وعدهٔ ویرایش‌شده'])->assertOk()->assertJsonPath('menu.title', 'وعدهٔ ویرایش‌شده');
        $this->actingAs($manager)->withHeaders($managerHeaders)->patchJson('/api/admin/nutrition/menus/'.$menuId.'/status', ['status' => 'published'])->assertOk();
        $this->actingAs($manager)->withHeaders($managerHeaders)->patchJson('/api/admin/nutrition/menus/'.$menuId, ['title' => 'ویرایش پس از انتشار'])->assertConflict();
        $this->actingAs($guardian)->withHeaders($guardianHeaders)->getJson('/api/nutrition/menus')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.available_capacity', 1);

        $placed = $this->actingAs($guardian)->withHeaders($guardianHeaders)->postJson('/api/nutrition/menus/'.$menuId.'/orders', ['student_id' => $student->id])->assertCreated()->assertJsonPath('order.status', 'reserved');
        $orderId = $placed->json('order.id');
        $this->actingAs($guardian)->withHeaders($guardianHeaders)->postJson('/api/nutrition/menus/'.$menuId.'/orders', ['student_id' => $student->id])->assertConflict();
        $this->actingAs($guardian)->withHeaders($guardianHeaders)->postJson('/api/nutrition/menus/'.$menuId.'/orders', ['student_id' => $foreignStudent->id])->assertNotFound();
        $this->actingAs($guardian)->withHeaders($guardianHeaders)->postJson('/api/nutrition/menus/'.$menuId.'/orders', ['student_id' => $secondStudent->id])->assertConflict();
        $this->actingAs($manager)->withHeaders($managerHeaders)->getJson('/api/admin/nutrition/orders')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $orderId);
        $this->actingAs($guardian)->withHeaders($guardianHeaders)->getJson('/api/nutrition/my-orders')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.student.id', $student->id);

        $this->actingAs($guardian)->withHeaders($guardianHeaders)->patchJson('/api/nutrition/my-orders/'.$orderId, [])->assertOk()->assertJsonPath('order.status', 'cancelled');
        $this->actingAs($guardian)->withHeaders($guardianHeaders)->postJson('/api/nutrition/menus/'.$menuId.'/orders', ['student_id' => $secondStudent->id])->assertCreated();
        $this->actingAs($manager)->withHeaders($managerHeaders)->patchJson('/api/admin/nutrition/menus/'.$menuId.'/status', ['status' => 'cancelled'])->assertOk()->assertJsonPath('menu.status', 'cancelled');
        $this->assertDatabaseHas('nutrition_orders', ['id' => $orderId, 'status' => 'cancelled']);
        $this->assertDatabaseHas('audit_events', ['organization_id' => $organization->id, 'event_key' => 'nutrition.menu.status_changed']);
        $this->actingAs($guardian)->withHeaders($guardianHeaders)->getJson('/api/nutrition/my-orders')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_menu_and_delivery_workflow_rejects_invalid_cutoffs_and_outcomes_before_service(): void
    {
        $organization = $this->organization();
        $manager = $this->user('Nutrition workflow manager');
        $guardian = $this->user('Nutrition workflow guardian');
        $this->membership($organization, $manager, 'school_manager');
        $this->membership($organization, $guardian, 'guardian');
        $student = $this->familyStudent($organization, $manager, $guardian, 'NUT-WORKFLOW');
        $managerHeaders = $this->headers($organization, 'school_manager');
        $guardianHeaders = $this->headers($organization, 'guardian');
        $service = now()->addHours(3);
        $cutoff = now()->addHours(4);

        $this->actingAs($manager)->withHeaders($managerHeaders)->postJson('/api/admin/nutrition/menus', [
            'title' => 'Cutoff invalid', 'service_at' => $service->toDateTimeString(), 'order_closes_at' => $cutoff->toDateTimeString(),
        ])->assertUnprocessable();
        $validCutoff = now()->addHour();
        $menu = $this->actingAs($manager)->withHeaders($managerHeaders)->postJson('/api/admin/nutrition/menus', [
            'title' => 'Delivery workflow', 'service_at' => $service->toDateTimeString(), 'order_closes_at' => $validCutoff->toDateTimeString(),
        ])->assertCreated();
        $menuId = $menu->json('menu.id');
        $this->actingAs($manager)->withHeaders($managerHeaders)->patchJson('/api/admin/nutrition/menus/'.$menuId.'/status', ['status' => 'published'])->assertOk();
        $order = $this->actingAs($guardian)->withHeaders($guardianHeaders)->postJson('/api/nutrition/menus/'.$menuId.'/orders', ['student_id' => $student->id])->assertCreated();
        $this->actingAs($manager)->withHeaders($managerHeaders)->patchJson('/api/admin/nutrition/orders/'.$order->json('order.id'), ['status' => 'served'])->assertUnprocessable();
        $this->actingAs($guardian)->withHeaders($guardianHeaders)->patchJson('/api/admin/nutrition/orders/'.$order->json('order.id'), ['status' => 'served'])->assertForbidden();
        $this->travelTo($service->copy()->addMinute());
        $this->actingAs($manager)->withHeaders($managerHeaders)->patchJson('/api/admin/nutrition/orders/'.$order->json('order.id'), ['status' => 'served'])->assertOk()->assertJsonPath('order.status', 'served');
        $this->assertDatabaseHas('nutrition_orders', ['id' => $order->json('order.id'), 'status' => 'served']);
        $this->travelBack();
    }
}
