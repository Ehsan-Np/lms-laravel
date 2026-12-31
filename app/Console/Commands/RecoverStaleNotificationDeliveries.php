<?php

namespace App\Console\Commands;

use App\Jobs\DeliverNotification;
use App\Models\NotificationDelivery;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RecoverStaleNotificationDeliveries extends Command
{
    protected $signature = 'notifications:recover-stale {--minutes=15}';

    protected $description = 'Requeue notification deliveries left in the sending state by a terminated worker.';

    public function handle(): int
    {
        $minutes = max(5, min(60, (int) $this->option('minutes')));
        $cutoff = now()->subMinutes($minutes);
        $recovered = 0;
        NotificationDelivery::where('status', 'sending')->where('updated_at', '<=', $cutoff)->orderBy('id')->chunkById(100, function ($rows) use ($cutoff, &$recovered) {
            foreach ($rows as $row) {
                $deliveryId = DB::transaction(function () use ($row, $cutoff) {
                    $locked = NotificationDelivery::whereKey($row->id)->lockForUpdate()->first();
                    if (! $locked || $locked->status !== 'sending' || $locked->updated_at->gt($cutoff)) {
                        return null;
                    }$locked->update(['status' => 'retrying', 'error_message' => 'ارسال قبلی پیش از ثبت نتیجه متوقف شد؛ ارسال مجدد در صف قرار گرفت.']);

                    return $locked->id;
                }, 3);
                if (! $deliveryId) {
                    continue;
                }DeliverNotification::dispatch($deliveryId)->onQueue('notifications')->afterCommit();
                $recovered++;
            }
        });
        $this->info("Recovered {$recovered} stale notification deliveries.");

        return self::SUCCESS;
    }
}
