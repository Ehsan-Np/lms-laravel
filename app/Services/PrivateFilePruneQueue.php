<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class PrivateFilePruneQueue
{
    /** @return array{0:int,1:int} deleted file count, failed file count */
    public function process(): array
    {
        $removed = 0;
        $failed = 0;
        DB::table('attachment_prune_queue')->orderBy('id')->chunkById(100, function ($items) use (&$removed, &$failed) {
            foreach ($items as $item) {
                try {
                    $deleted = DB::transaction(function () use ($item) {
                        $locked = DB::table('attachment_prune_queue')->where('id', $item->id)->lockForUpdate()->first();
                        if (! $locked) {
                            return false;
                        }
                        $disk = Storage::disk('private');
                        if ($locked->disk_path !== '' && $disk->exists($locked->disk_path) && ! $disk->delete($locked->disk_path)) {
                            throw new RuntimeException('Private storage deletion failed.');
                        }
                        DB::table('attachment_prune_queue')->where('id', $locked->id)->delete();

                        return true;
                    }, 3);
                    if ($deleted) {
                        $removed++;
                    }
                } catch (Throwable $error) {
                    DB::table('attachment_prune_queue')->where('id', $item->id)->increment('attempts', 1, ['last_error_class' => get_class($error), 'updated_at' => now()]);
                    logger()->warning('Queued private file deletion failed', ['queue_id' => $item->id, 'exception' => get_class($error)]);
                    $failed++;
                }
            }
        });

        return [$removed, $failed];
    }
}
