<?php

namespace App\Console\Commands;

use App\Services\DemoWorkspaceManager;
use Illuminate\Console\Command;
use Throwable;

class RemoveDemoWorkspace extends Command
{
    protected $signature = 'schoolyar:demo-remove {--force : Confirm removal of only the marked synthetic demo tenant}';

    protected $description = 'Remove the positively marked demo tenant and its synthetic accounts without touching other tenants';

    public function handle(DemoWorkspaceManager $workspace): int
    {
        if (! config('demo.reset_enabled')) {
            $this->error('DEMO_RESET_ENABLED=true لازم است؛ حذف دمو خاموش است.');

            return self::FAILURE;
        }
        if (! $this->option('force') && ! $this->confirm('فقط سازمان و حساب‌های ساختگی دمو حذف شوند؟')) {
            return self::SUCCESS;
        }
        try {
            $removed = $workspace->remove();
        } catch (Throwable $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
        $this->info($removed ? 'Demo tenant and its verified synthetic accounts were removed.' : 'No imported demo tenant was found.');

        return self::SUCCESS;
    }
}
