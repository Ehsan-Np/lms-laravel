<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Reminder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReminderRecurrenceTest extends TestCase
{
    use RefreshDatabase;

    private function setupActor(): array
    {
        $org = Organization::create(['id' => (string) Str::ulid(), 'name' => 'Reminder school', 'slug' => 'reminder-'.Str::lower(Str::random(8)), 'type' => 'school', 'status' => 'active']);
        $user = User::create(['id' => (string) Str::ulid(), 'name' => 'Teacher', 'password' => 'long-test-password', 'status' => 'active', 'password_change_required' => false]);
        OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $user->id, 'role_key' => 'teacher', 'permissions' => [], 'status' => 'active']);

        return [$org, $user, ['X-Organization-ID' => $org->id, 'X-Organization-Role' => 'teacher']];
    }

    public function test_user_can_create_bounded_recurring_reminder(): void
    {
        [$org,$user,$headers] = $this->setupActor();
        $start = now()->addDay();
        $end = now()->addMonth();
        $response = $this->actingAs($user)->withHeaders($headers)->postJson('/api/reminders', ['title' => 'Weekly review', 'body' => 'Check progress', 'remind_at' => $start->toIso8601String(), 'recurrence' => 'weekly', 'recurrence_until' => $end->toDateString()])->assertCreated()->assertJsonPath('reminder.recurrence', 'weekly');
        $this->assertDatabaseHas('reminders', ['id' => $response->json('reminder.id'), 'organization_id' => $org->id, 'recurrence' => 'weekly', 'status' => 'scheduled']);
        $this->assertNotNull($response->json('reminder.series_id'));
    }

    public function test_recurrence_end_date_is_required_and_capped(): void
    {
        [$org,$user,$headers] = $this->setupActor();
        $start = now()->addDay()->toIso8601String();
        $this->actingAs($user)->withHeaders($headers)->postJson('/api/reminders', ['title' => 'Missing end', 'remind_at' => $start, 'recurrence' => 'daily'])->assertUnprocessable()->assertJsonValidationErrors('recurrence_until');
        $this->actingAs($user)->withHeaders($headers)->postJson('/api/reminders', ['title' => 'Too long', 'remind_at' => $start, 'recurrence' => 'daily', 'recurrence_until' => now()->addYears(2)->toDateString()])->assertUnprocessable()->assertJsonValidationErrors('recurrence_until');
    }

    public function test_cancelling_any_occurrence_cancels_the_scheduled_series(): void
    {
        [$org,$user,$headers] = $this->setupActor();
        $series = (string) Str::ulid();
        $first = (string) Str::ulid();
        $second = (string) Str::ulid();
        foreach ([[$first, now()->addDay()], [$second, now()->addWeek()]] as [$id,$at]) {
            Reminder::create(['id' => $id, 'series_id' => $series, 'organization_id' => $org->id, 'created_by' => $user->id, 'title' => 'Reminder', 'remind_at' => $at, 'recurrence' => 'weekly', 'recurrence_until' => now()->addMonth(), 'status' => 'scheduled']);
        }
        $this->actingAs($user)->withHeaders($headers)->deleteJson('/api/reminders/'.$first)->assertOk()->assertJsonPath('cancelled_occurrences', 2);
        $this->assertDatabaseHas('reminders', ['id' => $first, 'status' => 'cancelled']);
        $this->assertDatabaseHas('reminders', ['id' => $second, 'status' => 'cancelled']);
    }

    public function test_dispatch_marks_due_occurrence_and_schedules_the_next_one_once(): void
    {
        [$org,$user] = $this->setupActor();
        $series = (string) Str::ulid();
        $id = (string) Str::ulid();
        Reminder::create(['id' => $id, 'series_id' => $series, 'organization_id' => $org->id, 'created_by' => $user->id, 'title' => 'Daily review', 'body' => 'Check', 'remind_at' => now()->subDay(), 'recurrence' => 'daily', 'recurrence_until' => now()->addDays(3)->toDateString(), 'status' => 'scheduled']);
        $this->artisan('reminders:dispatch-due')->assertExitCode(0);
        $this->assertDatabaseHas('reminders', ['id' => $id, 'status' => 'sent']);
        $this->assertDatabaseCount('reminders', 2);
        $this->assertDatabaseHas('reminders', ['series_id' => $series, 'status' => 'scheduled', 'recurrence' => 'daily']);
    }
}
