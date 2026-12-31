<?php

use App\Services\DemoSettingsService;
use Illuminate\Support\Facades\Schedule;

Schedule::command('queue:prune-batches --hours=72')->daily();
Schedule::command('queue:monitor redis:default,redis:notifications --max=100')->everyFiveMinutes();
Schedule::command('notifications:recover-stale --minutes=15')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('reminders:dispatch-due')->everyMinute()->withoutOverlapping();
Schedule::command('announcements:publish-scheduled')->everyMinute()->withoutOverlapping();
Schedule::command('exams:auto-submit-expired')->everyMinute()->withoutOverlapping();
Schedule::command('exam-assets:prune-unattached --hours=24')->hourly()->withoutOverlapping();
Schedule::command('private-files:prune-queue')->everyFiveMinutes()->withoutOverlapping();
// Demo rebuild is opt-in and protected by DEMO_MODE, DEMO_RESET_ENABLED, and an exact dedicated DB identity check.
if (config('demo.enabled') && config('demo.reset_enabled') && app(DemoSettingsService::class)->isEnabled()) {
    Schedule::command('schoolyar:demo-reset --force')->dailyAt('03:15')->withoutOverlapping();
}

// Audit data is intentionally retained; no automatic pruning of the immutable audit trail.
