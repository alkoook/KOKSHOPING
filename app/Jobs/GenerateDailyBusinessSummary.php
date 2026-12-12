<?php

namespace App\Jobs;

use App\Models\DailyBusinessSummary;
use App\Services\DailyBusinessSummaryService;
use App\Services\TelegramService;
use DomainException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class GenerateDailyBusinessSummary implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 90;

    public array $backoff = [60, 300];

    public function __construct(public int $summaryId) {}

    public function handle(DailyBusinessSummaryService $summaries, TelegramService $telegram): void
    {
        Cache::lock('daily-summary:'.$this->summaryId, 120)->block(3, function () use ($summaries, $telegram): void {
            $summary = DailyBusinessSummary::query()->findOrFail($this->summaryId);
            if ($summary->status === 'sent') {
                return;
            }
            try {
                if (! $telegram->enabledFor('administrative')) {
                    throw new DomainException('Telegram administrative notifications are disabled.');
                }
                if (! $summary->message) {
                    $snapshot = $summaries->snapshot($summary->business_date->toDateString());
                    $summary->forceFill([
                        'status' => 'sending',
                        'snapshot' => $snapshot,
                        'message' => $summaries->message($snapshot),
                        'generated_at' => now(),
                        'error_message' => null,
                    ])->save();
                }
                $parts = $this->parts($summary->message);
                for ($index = $summary->delivered_parts; $index < count($parts); $index++) {
                    $telegram->send($parts[$index]);
                    $summary->forceFill(['delivered_parts' => $index + 1])->save();
                }
                $summary->forceFill(['status' => 'sent', 'sent_at' => now(), 'error_message' => null])->save();
            } catch (Throwable $exception) {
                $summary->forceFill(['status' => 'failed', 'error_message' => 'تعذر إنشاء الملخص أو إرساله. راجع سجل المهام.'])->save();
                Log::warning('Daily business summary failed', ['summary_id' => $summary->id, 'exception' => $exception::class]);
                throw $exception;
            }
        });
    }

    /** @return list<string> */
    private function parts(string $message): array
    {
        $parts = [];
        while ($message !== '') {
            $parts[] = mb_substr($message, 0, 3900);
            $message = mb_substr($message, 3900);
        }

        return $parts;
    }
}
