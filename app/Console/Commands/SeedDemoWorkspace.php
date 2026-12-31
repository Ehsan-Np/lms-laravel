<?php

namespace App\Console\Commands;

use App\Services\DemoWorkspaceManager;
use Illuminate\Console\Command;
use Throwable;

class SeedDemoWorkspace extends Command
{
    protected $signature = 'schoolyar:demo-seed';

    protected $description = 'Import only the isolated, synthetic demo tenant into an installed Schoolyar application';

    public function handle(DemoWorkspaceManager $workspace): int
    {
        try {
            $organization = $workspace->import();
        } catch (Throwable $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        $this->info('Synthetic demo tenant imported: '.$organization->name.' ('.$organization->slug.').');
        $this->line('No existing organization, installation record, or provider credential was overwritten.');

        return self::SUCCESS;
    }
}
