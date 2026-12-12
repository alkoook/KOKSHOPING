<?php

namespace App\Jobs;

use App\Services\TelegramService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendTelegramMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 15;

    public array $backoff = [20, 90];

    public function __construct(public string $eventKey, public string $message) {}

    public function handle(TelegramService $telegram): void
    {
        $key = 'telegram.delivered:'.hash('sha256', $this->eventKey);
        Cache::lock($key.':lock', 20)->block(3, function () use ($key, $telegram): void {
            if (Cache::has($key)) {
                return;
            }
            $telegram->send($this->message);
            Cache::put($key, true, now()->addDays(30));
        });
    }

    public function failed(?Throwable $exception): void
    {
        try {
            Cache::forget('telegram.queued:'.hash('sha256', $this->eventKey));
        } catch (Throwable) {
        }
        Log::warning('تعذر إرسال إشعار Telegram', ['event' => $this->eventKey, 'type' => $exception ? $exception::class : null]);
    }
}
