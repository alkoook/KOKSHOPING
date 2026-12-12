<?php

namespace App\Console\Commands;

use App\Models\BackgroundTask;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

#[Signature('background:prune')]
#[Description('حذف ملفات التقارير الخاصة بعد 30 يوماً مع إبقاء سجل المهمة')]
class PruneBackgroundExports extends Command
{
    public function handle(): int
    {
        BackgroundTask::query()->whereNotNull('file_path')->where('finished_at', '<', now()->subDays(30))
            ->chunkById(100, function ($tasks): void {
                foreach ($tasks as $task) {
                    if (! str_starts_with($task->file_path, 'private/background-reports/')) {
                        continue;
                    }
                    Storage::disk('local')->delete($task->file_path);
                    $task->update(['file_path' => null]);
                }
            });

        return self::SUCCESS;
    }
}
