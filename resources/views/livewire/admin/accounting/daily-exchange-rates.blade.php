<div class="space-y-6">
    <x-page-header title="أسعار الصرف اليومية" description="سعر الدولار مقابل الليرة السورية، مع حفظ المصدر والتاريخ. لا يتغير أي مستند مُرحّل عند التصحيح." />
    <section class="kok-card p-5">
        <form wire:submit="save" class="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
            <label class="kok-field"><span class="kok-label">تاريخ العمل</span><input type="date" wire:model.live="businessDate" class="kok-input" required></label>
            <label class="kok-field"><span class="kok-label">ليرة لكل دولار</span><input type="text" inputmode="decimal" wire:model="sypPerUsd" class="kok-input" dir="ltr" required></label>
            <label class="kok-field"><span class="kok-label">فئة الليرة المدخلة</span><select wire:model="denomination" class="kok-input"><option value="new">الليرة الجديدة</option><option value="old">الليرة القديمة</option></select></label>
            <label class="kok-field"><span class="kok-label">مصدر السعر</span><input wire:model="source" class="kok-input" required></label>
            <button type="submit" class="kok-btn kok-btn-primary self-end">حفظ السعر</button>
            <label class="kok-field sm:col-span-2 xl:col-span-5"><span class="kok-label">سبب التصحيح عند وجود سعر لهذا اليوم</span><input wire:model="correctionReason" class="kok-input" placeholder="مطلوب عند تصحيح سعر مسجل"></label>
        </form>
        @foreach(['businessDate', 'sypPerUsd', 'denomination', 'source', 'correctionReason'] as $field) @error($field)<p class="mt-2 text-sm text-red-700" role="alert">{{ $message }}</p>@enderror @endforeach
    </section>
    <section class="kok-card p-5" aria-live="polite">
        <h2 class="font-bold">السعر الفعّال لتاريخ {{ $businessDate }}</h2>
        @if($effective)
            <p class="mt-2 text-xl font-black" dir="ltr">1 USD = {{ $effective->rate }} SYP</p>
            <p class="mt-2 text-sm text-[var(--kok-muted)]">{{ $inherited ? 'سعر موروث من تاريخ سابق' : 'سعر مسجل في التاريخ المحدد' }} — تاريخ المصدر: {{ $effective->effective_on->toDateString() }} — {{ $effective->source }}</p>
        @else
            <p class="mt-2 text-sm text-amber-700 dark:text-amber-300">لا يوجد سعر معتمد في هذا التاريخ أو قبله. تُحظر التحويلات التي تحتاج إلى سعر حتى إدخاله.</p>
        @endif
    </section>
    <section class="kok-table-wrap overflow-x-auto">
        <div class="p-4"><h2 class="font-bold">السجل التاريخي</h2></div>
        <table class="kok-table min-w-[640px]"><thead><tr><th>التاريخ</th><th>سعر SYP لكل USD</th><th>المصدر</th><th>نوع السجل</th><th>المسؤول</th></tr></thead><tbody>
            @forelse($history as $rate)<tr><td>{{ $rate->effective_on->toDateString() }}</td><td dir="ltr">{{ $rate->rate }}</td><td>{{ $rate->source }}</td><td>{{ $rate->is_override ? 'تصحيح معتمد' : 'إدخال أصلي' }}</td><td>{{ $rate->createdBy?->name ?? 'غير متاح' }}</td></tr>
            @empty<tr><td colspan="5">لم تُسجل أسعار بعد.</td></tr>@endforelse
        </tbody></table>
        <div class="p-4">{{ $history->links() }}</div>
    </section>
</div>
