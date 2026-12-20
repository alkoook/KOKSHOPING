<section id="telegram-settings" class="kok-card space-y-4 p-5" aria-label="تكامل Telegram">
    <div><h2 class="text-lg font-black">✈ تكامل Telegram</h2><p class="text-sm text-[var(--kok-muted)]">إشعارات مستقلة لكل حدث. يبقى رمز البوت مشفرًا ولا يظهر بعد الحفظ.</p></div>
    <form wire:submit="save" class="grid gap-4 md:grid-cols-2">
        <label class="flex items-center gap-3"><input type="checkbox" wire:model="enabled"><span>تفعيل Telegram</span></label>
        <div></div>
        <label class="kok-field"><span class="kok-label">رمز البوت الجديد</span><input type="password" wire:model="botToken" autocomplete="new-password" dir="ltr" class="kok-input" placeholder="اتركه فارغًا للاحتفاظ بالرمز الحالي">@error('botToken')<small class="text-red-600">{{ $message }}</small>@enderror</label>
        <label class="kok-field"><span class="kok-label">معرّف المحادثة أو المجموعة</span><input wire:model="chatId" dir="ltr" class="kok-input">@error('chatId')<small class="text-red-600">{{ $message }}</small>@enderror</label>
        <fieldset class="grid gap-3 rounded-xl border border-[var(--kok-border)] p-4 md:col-span-2 sm:grid-cols-2"><legend class="px-2 font-bold">الأحداث المفعلة</legend>
            @foreach(['new_orders' => 'طلبات المتجر الجديدة', 'order_status' => 'تغييرات حالة الطلب', 'payment' => 'اعتماد الدفعات ورفضها', 'sales_invoice' => 'فواتير البيع', 'purchase_invoice' => 'فواتير الشراء', 'low_stock' => 'تنبيهات نقص المخزون', 'administrative' => 'الأحداث الإدارية المهمة', 'customer_feedback' => 'آراء واقتراحات العملاء'] as $event => $label)
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="events.{{ $event }}"><span>{{ $label }}</span></label>
            @endforeach
        </fieldset>
        <div class="flex flex-wrap gap-2 md:col-span-2"><button class="kok-btn kok-btn-primary" wire:loading.attr="disabled">حفظ إعدادات Telegram</button><button type="button" class="kok-btn kok-btn-secondary" wire:click="testConnection" wire:loading.attr="disabled">فحص الاتصال</button><button type="button" class="kok-btn kok-btn-secondary" wire:click="sendTest" wire:loading.attr="disabled">إرسال رسالة اختبار</button></div>
    </form>
    <p role="status" class="text-sm text-[var(--kok-muted)]">{{ $status }}</p>
    <p role="status" class="text-sm {{ $queueWorkerActive ? 'text-emerald-700 dark:text-emerald-300' : 'text-amber-700 dark:text-amber-300' }}">{{ $queueWorkerActive ? 'عامل الإشعارات الخلفية نشط.' : 'عامل الإشعارات الخلفية غير نشط. لن تُرسل إشعارات الطلبات حتى يعمل cron والصف.' }}</p>
</section>
