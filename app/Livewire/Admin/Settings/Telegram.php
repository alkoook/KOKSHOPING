<?php

namespace App\Livewire\Admin\Settings;

use App\Models\Setting;
use App\Services\AuditService;
use App\Services\TelegramService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Livewire\Component;
use Throwable;

class Telegram extends Component
{
    public bool $enabled = false;

    public string $botToken = '';

    public string $chatId = '';

    public array $events = [];

    public string $status = '';

    public function mount(TelegramService $telegram): void
    {
        abort_unless(auth()->user()->can('settings.manage'), 403);
        $this->enabled = Setting::query()->where('key', 'telegram.enabled')->value('value') === '1';
        $this->chatId = $telegram->chatId() ?? '';
        foreach (TelegramService::EVENTS as $event) {
            $this->events[$event] = Setting::query()->where('key', 'telegram.event.'.$event)->value('value') === '1';
        }
        $this->status = $telegram->token() ? 'الرمز محفوظ بأمان. لم يتم فحص الاتصال بعد.' : 'رمز البوت غير مهيأ.';
    }

    public function save(AuditService $audit): void
    {
        abort_unless(auth()->user()->can('settings.manage'), 403);
        $validated = $this->validate([
            'enabled' => ['boolean'],
            'botToken' => ['nullable', 'regex:/^\d{6,15}:[A-Za-z0-9_-]{30,100}$/'],
            'chatId' => ['nullable', 'regex:/^-?\d{1,20}$/'],
            'events' => ['array'],
            'events.*' => ['boolean'],
        ], ['botToken.regex' => 'صيغة رمز البوت غير صحيحة.', 'chatId.regex' => 'معرّف المحادثة غير صحيح.']);
        if ($validated['enabled'] && blank($validated['botToken']) && ! Setting::query()->where('key', 'telegram.bot_token')->exists()) {
            $this->addError('botToken', 'أدخل رمز البوت قبل تفعيل التكامل.');

            return;
        }
        if ($validated['enabled'] && blank($validated['chatId'])) {
            $this->addError('chatId', 'أدخل معرّف المحادثة قبل التفعيل.');

            return;
        }

        DB::transaction(function () use ($validated, $audit): void {
            $values = ['telegram.enabled' => $validated['enabled'] ? '1' : '0', 'telegram.chat_id' => $validated['chatId']];
            foreach (TelegramService::EVENTS as $event) {
                $values['telegram.event.'.$event] = ! empty($validated['events'][$event]) ? '1' : '0';
            }
            if (filled($validated['botToken'])) {
                $values['telegram.bot_token'] = Crypt::encryptString($validated['botToken']);
            }
            foreach ($values as $key => $value) {
                Setting::query()->updateOrCreate(['key' => $key], ['value' => $value, 'type' => 'string', 'group' => 'telegram', 'is_public' => false]);
            }
            $audit->record('telegram.settings_updated', auth()->user(), auth()->user(), newValues: ['enabled' => $validated['enabled'], 'events' => $validated['events']], request: request());
        });
        $this->botToken = '';
        $this->status = 'تم حفظ الإعدادات. لم يتم فحص الاتصال بعد.';
        $this->dispatch('kok-toast', type: 'success', message: 'تم حفظ إعدادات Telegram.');
    }

    public function testConnection(TelegramService $telegram): void
    {
        abort_unless(auth()->user()->can('settings.manage'), 403);
        try {
            $this->status = $telegram->checkConnection() ? 'الاتصال بالبوت والمحادثة ناجح. اختبر إرسال رسالة للتأكد من صلاحية النشر.' : 'تعذر الوصول إلى البوت أو المحادثة المحددة؛ تحقق من الإعدادات ومعرّف المجموعة.';
        } catch (Throwable) {
            $this->status = 'تعذر فحص الاتصال؛ تحقق من الشبكة والإعدادات.';
        }
    }

    public function sendTest(TelegramService $telegram): void
    {
        abort_unless(auth()->user()->can('settings.manage'), 403);
        try {
            $telegram->send('رسالة اختبار من لوحة إدارة KOKILO.');
            $this->status = 'تم إرسال رسالة الاختبار.';
            $this->dispatch('kok-toast', type: 'success', message: $this->status);
        } catch (Throwable) {
            $this->status = 'فشل إرسال رسالة الاختبار؛ تحقق من البوت ومعرّف المحادثة.';
            $this->dispatch('kok-toast', type: 'error', message: $this->status);
        }
    }

    public function render(): View
    {
        abort_unless(auth()->user()->can('settings.manage'), 403);

        $lastWorker = Cache::get('background:worker:last_seen');
        $queueWorkerActive = config('queue.default') === 'database'
            && is_string($lastWorker)
            && Carbon::parse($lastWorker)->gte(now()->subMinutes(3));

        return view('livewire.admin.settings.telegram', ['queueWorkerActive' => $queueWorkerActive]);
    }
}
