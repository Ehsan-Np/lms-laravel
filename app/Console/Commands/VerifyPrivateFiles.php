<?php

namespace App\Console\Commands;

use App\Models\Attachment;
use App\Models\FamilyDocument;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Throwable;

class VerifyPrivateFiles extends Command
{
    protected $signature = 'private-files:verify {--limit=0 : Maximum rows to inspect; zero means all active rows}';

    protected $description = 'Verify that active private document files exist and encrypted family documents decrypt with the current APP_KEY.';

    public function handle(): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 0) {
            $this->error('Limit must be zero or a positive integer.');

            return self::INVALID;
        }
        $disk = Storage::disk('private');
        $checkedDocuments = $checkedAttachments = $failures = 0;
        $documents = FamilyDocument::query()->select(['id', 'disk_path'])->orderBy('id');
        if ($limit > 0) {
            $documents->limit($limit);
        }
        $documents->chunkById(100, function ($items) use ($disk, &$checkedDocuments, &$failures) {
            foreach ($items as $document) {
                $checkedDocuments++;
                try {
                    if (! $document->disk_path || ! $disk->exists($document->disk_path)) {
                        throw new \RuntimeException('missing');
                    }
                    Crypt::decryptString($disk->get($document->disk_path));
                } catch (Throwable) {
                    $failures++;
                    $this->warn("Family document {$document->id}: unavailable or undecryptable.");
                }
            }
        });
        $attachments = Attachment::query()->select(['id', 'disk_path'])->orderBy('id');
        if ($limit > 0) {
            $attachments->limit($limit);
        }
        $attachments->chunkById(100, function ($items) use ($disk, &$checkedAttachments, &$failures) {
            foreach ($items as $attachment) {
                $checkedAttachments++;
                try {
                    if (! $attachment->disk_path || ! $disk->exists($attachment->disk_path)) {
                        throw new \RuntimeException('missing');
                    }
                } catch (Throwable) {
                    $failures++;
                    $this->warn("Private attachment {$attachment->id}: unavailable.");
                }
            }
        });
        $this->info("Checked {$checkedDocuments} active encrypted family document(s) and {$checkedAttachments} active private attachment(s); {$failures} failure(s).");

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }
}
