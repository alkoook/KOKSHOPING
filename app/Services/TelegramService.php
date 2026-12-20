<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class TelegramService
{
    public const EVENTS = ['new_orders', 'order_status', 'payment', 'sales_invoice', 'purchase_invoice', 'low_stock', 'administrative', 'customer_feedback'];

    public function token(): ?string
    {
        $encrypted = Setting::query()->where('key', 'telegram.bot_token')->value('value');

        return $encrypted ? Crypt::decryptString($encrypted) : null;
    }

    public function chatId(): ?string
    {
        return Setting::query()->where('key', 'telegram.chat_id')->value('value');
    }

    public function enabledFor(string $event): bool
    {
        return in_array($event, self::EVENTS, true)
            && Setting::query()->where('key', 'telegram.enabled')->value('value') === '1'
            && Setting::query()->where('key', 'telegram.event.'.$event)->value('value') === '1';
    }

    public function checkConnection(): bool
    {
        $token = $this->token();
        if (! $token || ! $this->chatId()) {
            return false;
        }

        $bot = $this->request($token, 'getMe');
        if (! $bot->successful() || $bot->json('ok') !== true) {
            return false;
        }

        $chat = $this->request($token, 'getChat', ['chat_id' => $this->chatId()]);

        return $chat->successful() && $chat->json('ok') === true;
    }

    public function send(string $message): void
    {
        $token = $this->token();
        $chatId = $this->chatId();
        if (! $token || ! $chatId) {
            throw new RuntimeException('Telegram غير مهيأ.');
        }
        $response = $this->request($token, 'sendMessage', ['chat_id' => $chatId, 'text' => mb_substr($message, 0, 4096), 'disable_web_page_preview' => true]);
        if (! $response->successful() || $response->json('ok') !== true) {
            throw new RuntimeException('فشل إرسال رسالة Telegram.');
        }
    }

    private function request(string $token, string $method, array $parameters = []): Response
    {
        try {
            return Http::connectTimeout(3)->timeout(8)->post("https://api.telegram.org/bot{$token}/{$method}", $parameters);
        } catch (Throwable) {
            throw new RuntimeException('تعذر الاتصال بخدمة Telegram.');
        }
    }
}
