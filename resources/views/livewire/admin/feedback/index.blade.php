<div class="space-y-6">
    <x-page-header title="آراء واقتراحات الزبائن" description="ملاحظات العملاء المجهولة أو المسجّلة، مع صورها وحالات معالجتها. لا يُنشر أي محتوى تلقائياً." />
    @error('approval')<p role="alert" class="rounded-lg border border-red-500/40 p-3 text-sm text-red-700 dark:text-red-300">{{ $message }}</p>@enderror

    <div class="kok-card grid gap-3 p-4 md:grid-cols-3">
        <input wire:model.live.debounce.300ms="search" class="kok-input" placeholder="ابحث بالاسم أو الهاتف أو الرسالة…">
        <select wire:model.live="status" class="kok-input"><option value="">كل الحالات</option>@foreach($statuses as $item)<option value="{{ $item->value }}">{{ $item->label() }}</option>@endforeach</select>
        <select wire:model.live="type" class="kok-input"><option value="">كل الأنواع</option>@foreach($types as $item)<option value="{{ $item->value }}">{{ $item->label() }}</option>@endforeach</select>
    </div>

    <div class="space-y-4">
        @forelse($feedback as $item)
            <article wire:key="feedback-{{ $item->id }}" class="kok-card p-4 sm:p-5">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <span @class(['kok-badge', 'border-rose-500/40 text-rose-700 dark:text-rose-300' => $item->type->value === 'complaint', 'border-sky-500/40 text-sky-700 dark:text-sky-300' => $item->type->value === 'opinion', 'border-indigo-500/40 text-indigo-700 dark:text-indigo-300' => $item->type->value === 'suggestion'])>{{ $item->type->label() }}</span>
                            <span @class(['kok-badge', 'border-amber-500/40 text-amber-700 dark:text-amber-300' => $item->status->value === 'new', 'border-sky-500/40 text-sky-700 dark:text-sky-300' => $item->status->value === 'under_review', 'border-emerald-500/40 text-emerald-700 dark:text-emerald-300' => $item->status->value === 'resolved', 'border-slate-400/40 text-slate-600 dark:text-slate-300' => $item->status->value === 'archived'])>{{ $item->status->label() }}</span>
                            @if($item->is_approved)<span class="kok-badge border-emerald-500/40 text-emerald-700 dark:text-emerald-300">معروض للعموم</span>@endif
                            @if($item->publication_consent)<span class="kok-badge">وافق على نشر النص</span>@endif
                        </div>
                        <h3 class="mt-2 font-extrabold">{{ $item->publicName() }}</h3>
                        @if($item->phone)<p class="text-xs text-[var(--kok-muted)]" dir="ltr">{{ $item->phone }}</p>@endif
                        <p class="mt-1 text-xs text-[var(--kok-muted)]">{{ $item->created_at->timezone(config('app.business_timezone'))->format('Y-m-d H:i') }}</p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        @if($item->type !== \App\Enums\FeedbackType::Complaint && ($item->publication_consent || $item->is_approved))<button type="button" wire:click="toggleApprove({{ $item->id }})" class="kok-btn kok-btn-secondary">{{ $item->is_approved ? 'إلغاء العرض' : 'عرض للعموم' }}</button>@endif
                        @if($item->status !== \App\Enums\FeedbackStatus::Archived)<button type="button" wire:click="setStatus({{ $item->id }}, 'archived')" class="kok-btn kok-btn-secondary">أرشفة</button>@endif
                    </div>
                </div>

                <p class="mt-3 whitespace-pre-line text-sm leading-relaxed">{{ $item->message }}</p>

                @if($item->images->isNotEmpty())
                    <div class="mt-3 flex flex-wrap gap-2">
                        @foreach($item->images as $image)
                            <button type="button" wire:click="previewImage({{ $image->id }})" class="overflow-hidden rounded-lg border border-[var(--kok-border)]" aria-label="عرض الصورة بالحجم الكامل"><img src="{{ route('admin.feedback.image', $image) }}" alt="صورة مرفقة" loading="lazy" class="h-20 w-20 object-cover"></button>
                        @endforeach
                    </div>
                @endif

                <div class="mt-4 flex flex-wrap items-end gap-3 border-t border-[var(--kok-border)] pt-3">
                    <label class="kok-field"><span class="kok-label">الحالة</span><select wire:change="setStatus({{ $item->id }}, $event.target.value)" class="kok-input"><option value="{{ $item->status->value }}" selected>{{ $item->status->label() }}</option>@foreach($statuses as $statusItem)@if($statusItem->value !== $item->status->value)<option value="{{ $statusItem->value }}">{{ $statusItem->label() }}</option>@endif @endforeach</select></label>
                    <button type="button" wire:click="editNotes({{ $item->id }})" class="kok-btn kok-btn-secondary">ملاحظة داخلية</button>
                </div>

                @if($editingNotesId === $item->id)
                    <div class="mt-3 rounded-lg border border-[var(--kok-border)] p-3">
                        <label class="kok-field"><span class="kok-label">الملاحظة الداخلية (خاصة بالفريق)</span><textarea wire:model="notes" rows="3" class="kok-input"></textarea></label>
                        <div class="mt-2 flex gap-2"><button type="button" wire:click="saveNotes" class="kok-btn kok-btn-primary">حفظ الملاحظة</button><button type="button" wire:click="cancelNotes" class="kok-btn kok-btn-secondary">إلغاء</button></div>
                    </div>
                @endif
            </article>
        @empty
            <x-empty-state title="لا توجد ملاحظات" description="ستظهر آراء العملاء واقتراحاتهم هنا فور استلامها." />
        @endforelse
    </div>

    <div>{{ $feedback->links() }}</div>

    @if($previewImage)
        <div class="fixed inset-0 z-50 grid place-items-center bg-black/70 p-4" x-data="{ open: true }" x-on:keydown.escape.window="open = false; $wire.closePreview()" role="dialog" aria-modal="true" aria-label="معاينة الصورة">
            <div class="relative max-h-[90dvh] max-w-[90vw]">
                <img src="{{ route('admin.feedback.image', $previewImage) }}" alt="معاينة الصورة بالحجم الكامل" class="max-h-[85dvh] max-w-[85vw] rounded-lg object-contain">
                <button type="button" wire:click="closePreview" class="absolute -top-3 -left-3 grid h-9 w-9 place-items-center rounded-full bg-white text-lg font-bold text-black shadow" aria-label="إغلاق المعاينة">×</button>
            </div>
        </div>
    @endif
</div>
