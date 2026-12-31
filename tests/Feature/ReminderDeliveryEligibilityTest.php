<?php

namespace Tests\Feature;

use App\Models\Family;
use App\Models\FamilyGuardian;
use App\Models\Organization;
use App\Models\Reminder;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReminderDeliveryEligibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_due_reminder_does_not_deliver_to_guardians_of_a_foreign_linked_family(): void
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Reminder tenant', 'slug' => 'reminder-tenant-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $foreign = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Foreign reminder tenant', 'slug' => 'foreign-reminder-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $guardian = User::create(['id' => (string) Str::ulid(), 'name' => 'Foreign family guardian', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        $family = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $foreign->id, 'created_by' => $guardian->id, 'title' => 'Foreign family', 'registration_status' => 'approved']);
        FamilyGuardian::create(['id' => (string) Str::ulid(), 'family_id' => $family->id, 'user_id' => $guardian->id, 'name' => 'Foreign guardian', 'relationship' => 'mother', 'is_primary' => true, 'is_deceased' => false, 'can_pay' => true, 'can_view_financials' => true, 'verification_status' => 'otp_verified']);
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'family_id' => $family->id, 'student_number' => 'MISLINKED-REMINDER', 'first_name' => 'Local', 'last_name' => 'Student', 'registration_status' => 'active']);
        $reminder = Reminder::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $guardian->id, 'student_id' => $student->id, 'title' => 'Tenant-bound reminder', 'body' => 'Only local recipients', 'remind_at' => now()->subMinute(), 'channels' => ['in_app'], 'status' => 'scheduled']);
        $this->artisan('reminders:dispatch-due')->assertExitCode(0);
        $this->assertDatabaseHas('reminders', ['id' => $reminder->id, 'organization_id' => $org->id, 'status' => 'skipped']);
        $this->assertDatabaseMissing('lms_notifications', ['recipient_id' => $guardian->id, 'organization_id' => $org->id, 'event_key' => 'reminder.due']);
    }

    public function test_due_reminder_skips_deceased_guardians_and_does_not_extend_empty_recurring_series(): void
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Reminder school', 'slug' => 'reminder-'.Str::lower(Str::random(7)), 'type' => 'school', 'status' => 'active']);
        $guardian = User::create(['id' => (string) Str::ulid(), 'name' => 'Deceased guardian account', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        $family = Family::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'created_by' => $guardian->id, 'title' => 'Family', 'registration_status' => 'approved']);
        FamilyGuardian::create(['id' => (string) Str::ulid(), 'family_id' => $family->id, 'user_id' => $guardian->id, 'name' => 'Deceased guardian', 'relationship' => 'parent', 'is_primary' => true, 'is_deceased' => true, 'can_pay' => false, 'can_view_financials' => false, 'verification_status' => 'otp_verified']);
        $student = Student::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'family_id' => $family->id, 'student_number' => 'REMINDER-1', 'first_name' => 'Student', 'last_name' => 'One', 'registration_status' => 'active']);
        $series = (string) Str::ulid();
        $reminder = Reminder::create(['id' => (string) Str::ulid(), 'series_id' => $series, 'organization_id' => $org->id, 'created_by' => $guardian->id, 'student_id' => $student->id, 'title' => 'Upcoming task', 'body' => 'Reminder content', 'remind_at' => now()->subMinute(), 'recurrence' => 'daily', 'recurrence_until' => now()->addWeek(), 'channels' => ['in_app'], 'status' => 'scheduled']);
        Artisan::call('reminders:dispatch-due');
        $this->assertSame('skipped', $reminder->fresh()->status);
        $this->assertDatabaseCount('lms_notifications', 0);
        $this->assertDatabaseCount('reminders', 1);
    }
}
