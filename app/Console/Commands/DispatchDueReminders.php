<?php

namespace App\Console\Commands;

use App\Models\Reminder;
use App\Models\Student;
use App\Services\NotificationDispatcher;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DispatchDueReminders extends Command
{
    protected $signature = 'reminders:dispatch-due';

    protected $description = 'Queue due school reminders for their intended recipients.';

    public function handle(NotificationDispatcher $dispatcher): int
    {
        Reminder::where('status', 'scheduled')->where('remind_at', '<=', now())->orderBy('remind_at')->chunkById(100, function ($items) use ($dispatcher) {
            foreach ($items as $item) {
                DB::transaction(function () use ($item, $dispatcher) {
                    $reminder = Reminder::where('organization_id', $item->organization_id)->whereKey($item->id)->lockForUpdate()->first();
                    if (! $reminder || $reminder->status !== 'scheduled') {
                        return;
                    }
                    $org = $reminder->organization;
                    $recipients = [];
                    if ($reminder->student_id) {
                        $student = Student::where('organization_id', $reminder->organization_id)->where('registration_status', 'active')->whereKey($reminder->student_id)->with(['account', 'family' => fn ($family) => $family->where('organization_id', $reminder->organization_id)->where('registration_status', 'approved')->with('guardians.user')])->first();
                        foreach ($student?->family?->guardians ?? [] as $guardian) {
                            if ($guardian->user && ! $guardian->is_deceased && $guardian->family?->organization_id === $reminder->organization_id && $guardian->family?->registration_status === 'approved') {
                                $recipients[$guardian->user_id] = [$guardian->user, 'guardian'];
                            }
                        }
                        if ($student?->account && $student->account->status === 'active') {
                            $recipients[$student->user_id] = [$student->account, 'student'];
                        }
                    } else {
                        $creator = $reminder->creator;
                        if ($creator && $creator->status === 'active') {
                            $recipients[$creator->id] = [$creator, 'user'];
                        }
                    }
                    foreach ($recipients as [$user,$audience]) {
                        $dispatcher->notify($user, $org, 'reminder.due', $reminder->title, (string) $reminder->body, ['reminder_id' => $reminder->id, 'student_id' => $reminder->student_id], $audience, $reminder->channels ?: null);
                    }
                    $reminder->update(['status' => $recipients ? 'sent' : 'skipped', 'sent_at' => now()]);
                    if ($recipients) {
                        $this->scheduleNextOccurrence($reminder);
                    }
                }, 3);
            }
        });

        return self::SUCCESS;
    }

    private function scheduleNextOccurrence(Reminder $reminder): void
    {
        if (! $reminder->recurrence || ! $reminder->series_id || ! $reminder->recurrence_until) {
            return;
        }
        $until = CarbonImmutable::parse($reminder->recurrence_until)->endOfDay();
        $next = CarbonImmutable::parse($reminder->remind_at);
        $now = CarbonImmutable::now();
        for ($i = 0; $i < 370 && $next->lessThanOrEqualTo($now); $i++) {
            $next = $this->advance($next, $reminder->recurrence);
        }
        if ($next->greaterThan($until)) {
            return;
        }
        Reminder::create(['id' => (string) Str::ulid(), 'series_id' => $reminder->series_id, 'organization_id' => $reminder->organization_id, 'created_by' => $reminder->created_by, 'student_id' => $reminder->student_id, 'title' => $reminder->title, 'body' => $reminder->body, 'remind_at' => $next, 'recurrence' => $reminder->recurrence, 'recurrence_until' => $reminder->recurrence_until, 'channels' => $reminder->channels, 'status' => 'scheduled']);
    }

    private function advance(CarbonImmutable $date, string $frequency): CarbonImmutable
    {
        return match ($frequency) {
            'daily' => $date->addDay(),'weekly' => $date->addWeek(),'monthly' => $date->addMonthNoOverflow(),default => $date
        };
    }
}
