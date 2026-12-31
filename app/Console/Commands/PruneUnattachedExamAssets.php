<?php

namespace App\Console\Commands;

use App\Models\ExamQuestionAsset;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class PruneUnattachedExamAssets extends Command
{
    protected $signature = 'exam-assets:prune-unattached {--hours=24}';

    protected $description = 'Delete private exam images that were uploaded but never attached to a question.';

    public function handle(): int
    {
        $hours = max(24, min(720, (int) $this->option('hours')));
        $deleted = 0;
        ExamQuestionAsset::query()->whereNull('exam_id')->where('created_at', '<=', now()->subHours($hours))
            ->orderBy('id')->chunkById(100, function ($assets) use (&$deleted) {
                foreach ($assets as $asset) {
                    Storage::disk('private')->delete($asset->storage_path);
                    $asset->delete();
                    $deleted++;
                }
            });
        $this->info("Removed {$deleted} unattached exam image(s).");

        return self::SUCCESS;
    }
}
