<div class="space-y-6">
    <x-page-header title="سجل التدقيق" description="تسلسل العمليات الحساسة في الفواتير والمخزون والمدفوعات والإعدادات." />
    <section class="kok-card grid gap-3 p-4 md:grid-cols-4">
        <input wire:model.live.debounce.350ms="search" class="kok-input" placeholder="ابحث عن العملية أو الموظف" aria-label="البحث في سجل التدقيق">
        <select wire:model.live="event" class="kok-input" aria-label="نوع العملية">
            <option value="">كل العمليات</option>
            @foreach($events as $item)
                <option value="{{ $item }}">{{ \App\Services\UserFacingMessage::auditEvent($item) }}</option>
            @endforeach
        </select>
        <input type="date" wire:model.live="dateFrom" class="kok-input" aria-label="من تاريخ">
        <input type="date" wire:model.live="dateTo" class="kok-input" aria-label="إلى تاريخ">
    </section>
    <div class="space-y-3">
        @forelse($logs as $log)
            <article class="kok-card p-4" wire:key="audit-{{ $log->id }}">
                <h2 class="font-bold">{{ \App\Services\UserFacingMessage::auditEvent($log->event) }}</h2>
                <p class="mt-1 text-sm text-[var(--kok-muted)]">
                    {{ $log->actor?->name ?? 'النظام' }}
                    · <time datetime="{{ $log->created_at?->toIso8601String() }}">{{ $log->created_at?->format('Y-m-d H:i') }}</time>
                </p>
            </article>
        @empty
            <x-empty-state title="لا توجد عمليات مطابقة" description="غيّر عوامل التصفية أو نطاق التاريخ لعرض سجل آخر." />
        @endforelse
    </div>
    {{ $logs->links() }}
</div>
