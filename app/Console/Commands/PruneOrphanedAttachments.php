<?php

namespace App\Console\Commands;

use App\Models\Attachment;
use App\Services\PrivateFilePruneQueue;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class PruneOrphanedAttachments extends Command
{
    protected $signature = 'attachments:prune-orphans
        {--days= : Approved retention age in days; defaults to RETENTION_ORPHAN_ATTACHMENTS_DAYS}
        {--force : Permanently delete eligible orphan metadata and private files}
        {--confirm= : Must equal PRIVACY-RETENTION-EXECUTION to permit permanent deletion}';

    protected $description = 'Report or, after explicit policy approval, remove old private uploads that are not referenced by any supported record.';

    public function handle(PrivateFilePruneQueue $queue): int
    {
        $configuredDays = config('privacy.retention.orphan_attachments_days');
        $optionDays = $this->option('days');
        $days = $optionDays === null || $optionDays === '' ? $configuredDays : filter_var($optionDays, FILTER_VALIDATE_INT);

        if ($days === null) {
            if ($this->option('force')) {
                $this->error('Orphan attachment retention is not approved/configured. No data was changed.');

                return self::FAILURE;
            }
            $this->info('Automatic orphan cleanup is disabled: set RETENTION_ORPHAN_ATTACHMENTS_DAYS only after organization policy approval. No data was changed.');

            return self::SUCCESS;
        }

        if (! is_int($days)) {
            $days = filter_var($days, FILTER_VALIDATE_INT);
        }
        if ($days === false || $days < 30 || $days > 3650) {
            $this->error('The approved retention period must be an integer between 30 and 3650 days.');

            return self::INVALID;
        }

        if ($this->option('force') && $this->option('confirm') !== 'PRIVACY-RETENTION-EXECUTION') {
            $this->error('Permanent deletion is gated. Confirm policy approval and backup verification with --confirm=PRIVACY-RETENTION-EXECUTION.');

            return self::FAILURE;
        }

        $cutoff = now()->subDays($days);
        $query = Attachment::withTrashed()
            ->whereNull('conversation_id')
            ->whereNull('assignment_submission_id')
            ->whereNull('course_lesson_id')
            ->where('created_at', '<=', $cutoff)
            ->whereNotExists(function ($subquery): void {
                $subquery->selectRaw('1')->from('messages');
                if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                    $subquery->whereRaw('JSON_CONTAINS(messages.attachments, JSON_QUOTE(attachments.id))');
                } else {
                    $subquery->whereRaw('EXISTS (SELECT 1 FROM json_each(messages.attachments) AS message_attachment WHERE message_attachment.value = attachments.id)');
                }
            });
        $count = (clone $query)->count();
        $bytes = (int) (clone $query)->sum('size_bytes');
        $queued = (int) DB::table('attachment_prune_queue')->count();

        if (! $this->option('force')) {
            $this->info("Dry run: {$count} unreferenced private upload(s) older than {$days} days ({$bytes} bytes) are eligible; {$queued} file deletion(s) are queued for retry. No data was changed.");

            return self::SUCCESS;
        }

        $queuedNow = 0;
        $failed = 0;
        $query->orderBy('id')->chunkById(100, function ($items) use (&$queuedNow, &$failed, $cutoff): void {
            foreach ($items as $attachment) {
                try {
                    $queueId = DB::transaction(function () use ($attachment, $cutoff) {
                        $locked = Attachment::withTrashed()->whereKey($attachment->id)->lockForUpdate()->first();
                        if (! $locked
                            || $locked->conversation_id
                            || $locked->assignment_submission_id
                            || $locked->course_lesson_id
                            || $locked->created_at->gt($cutoff)
                            || DB::table('messages')->whereJsonContains('attachments', $locked->id)->exists()) {
                            return null;
                        }

                        $queueId = (string) Str::ulid();
                        DB::table('attachment_prune_queue')->insert([
                            'id' => $queueId,
                            'attachment_id' => $locked->id,
                            'disk_path' => $locked->disk_path ?? '',
                            'attempts' => 0,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                        $locked->forceDelete();

                        return $queueId;
                    }, 3);
                    if ($queueId) {
                        $queuedNow++;
                    }
                } catch (Throwable $error) {
                    $failed++;
                    logger()->warning('Orphan attachment cleanup enqueue failed', [
                        'attachment_id' => $attachment->id,
                        'exception' => get_class($error),
                    ]);
                }
            }
        });

        [$removed, $retryFailures] = $queue->process();
        $failed += $retryFailures;
        $this->info("Permanently removed {$queuedNow} orphan metadata record(s); {$removed} queued file(s) deleted; {$retryFailures} file deletion(s) remain queued for retry. Retention: {$days} days.");

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
