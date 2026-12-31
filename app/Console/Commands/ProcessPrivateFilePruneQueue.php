<?php

namespace App\Console\Commands;

use App\Services\PrivateFilePruneQueue;
use Illuminate\Console\Command;

class ProcessPrivateFilePruneQueue extends Command
{
    protected $signature = 'private-files:prune-queue';

    protected $description = 'Retry durable deletion of private files removed from application records.';

    public function handle(PrivateFilePruneQueue $queue): int
    {
        [$removed,$failed] = $queue->process();
        $this->info("Deleted {$removed} queued private file(s); {$failed} deletion(s) remain queued for retry.");

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
