<?php

namespace App\Console\Commands;

use App\Models\Announcement;
use App\Services\AnnouncementPublisher;
use App\Services\NotificationDispatcher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PublishScheduledAnnouncements extends Command
{
    protected $signature = 'announcements:publish-scheduled';

    protected $description = 'Publish scheduled announcements and enqueue their notifications.';

    public function handle(NotificationDispatcher $dispatcher, AnnouncementPublisher $publisher): int
    {
        Announcement::where('status', 'scheduled')->where('scheduled_at', '<=', now())->orderBy('scheduled_at')->chunkById(100, function ($items) use ($dispatcher, $publisher) {
            foreach ($items as $item) {
                DB::transaction(function () use ($item, $dispatcher, $publisher) {
                    $announcement = Announcement::whereKey($item->id)->lockForUpdate()->first();
                    if (! $announcement || $announcement->status !== 'scheduled') {
                        return;
                    }
                    $announcement->update(['status' => 'published', 'published_at' => now()]);
                    $publisher->dispatch($announcement, $dispatcher);
                }, 3);
            }
        });

        return self::SUCCESS;
    }
}
