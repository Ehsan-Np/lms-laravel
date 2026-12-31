<?php

namespace App\Console\Commands;

use App\Services\DemoWorkspaceManager;
use Illuminate\Console\Command;
use Throwable;

class ResetDemoWorkspace extends Command
{
    protected $signature = 'schoolyar:demo-reset {--force : Confirm removal and recreation of only the positively marked demo tenant}';

    protected $description = 'Rebuild only the synthetic demo tenant; never runs database migrations or drops application tables';

    public function handle(DemoWorkspaceManager $workspace): int
    {
        if (! config('demo.reset_enabled')) {
            $this->error('DEMO_RESET_ENABLED=true لازم است؛ reset دمو خاموش است.');

            return self::FAILURE;
        }
        if (! $this->option('force') && ! $this->confirm('فقط سازمان و حساب‌های ساختگی دمو حذف و دوباره ساخته شوند؟')) {
            return self::SUCCESS;
        }

        try {
            $organization = $workspace->reset();
        } catch (Throwable $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        $this->info('Demo tenant safely rebuilt: '.$organization->name.'. No schema migration or database-wide deletion was run.');

        return self::SUCCESS;
    }
}
