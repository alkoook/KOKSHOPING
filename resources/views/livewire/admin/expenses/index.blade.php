<div class="space-y-6">
    <x-page-header title="المصروفات" description="سجل قابل للتصفية مع تصنيف وطريقة دفع ومنشئ ومرفقات خاصة."><button wire:click="$set('showForm', true)" class="kok-btn kok-btn-primary">مصروف جديد</button></x-page-header>
    @if($showForm)
        <form wire:submit="save" class="kok-card grid gap-4 p-5 md:grid-cols-3">
            <label class="kok-field"><span class="kok-label">التصنيف *</span><select wire:model="categoryId" class="kok-input"><option value="">اختر</option>@foreach($categories as $category)<option value="{{ $category->id }}">{{ $category->name }}</option>@endforeach</select>@error('categoryId')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
            <label class="kok-field"><span class="kok-label">التاريخ *</span><input type="date" wire:model="expenseDate" class="kok-input"></label>
            <label class="kok-field"><span class="kok-label">الوصف *</span><input wire:model="description" class="kok-input"></label>
            <label class="kok-field"><span class="kok-label">المبلغ *</span><input wire:model="amount" dir="ltr" inputmode="decimal" class="kok-input">@error('amount')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
            <label class="kok-field"><span class="kok-label">العملة</span><input wire:model="currency" maxlength="3" dir="ltr" class="kok-input"></label>
            <label class="kok-field"><span class="kok-label">طريقة الدفع</span><select wire:model="paymentMethod" class="kok-input">@foreach($methods as $method)<option value="{{ $method->value }}">{{ $method->value }}</option>@endforeach</select></label>
            <label class="kok-field md:col-span-3"><span class="kok-label">المرفقات (PDF أو صور، حتى 10MB للملف)</span><input type="file" wire:model="attachments" multiple accept="application/pdf,image/jpeg,image/png,image/webp" class="kok-input">@error('attachments.*')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
            <label class="kok-field md:col-span-3"><span class="kok-label">ملاحظات</span><textarea wire:model="notes" class="kok-input"></textarea></label>
            <div class="flex gap-2 md:col-span-3"><button class="kok-btn kok-btn-primary" wire:loading.attr="disabled">حفظ</button><button type="button" wire:click="$set('showForm', false)" class="kok-btn kok-btn-secondary">إلغاء</button></div>
        </form>
    @endif
    <div class="kok-card grid gap-3 p-4 md:grid-cols-3"><input wire:model.live.debounce.350ms="search" class="kok-input" placeholder="الرقم أو الوصف…"><input type="date" wire:model.live="dateFrom" class="kok-input"><input type="date" wire:model.live="dateTo" class="kok-input"></div>
    <div class="kok-table-wrap"><table class="kok-table"><thead><tr><th>المصروف</th><th>التصنيف</th><th>الوصف</th><th>المبلغ</th><th>الطريقة</th><th>المرفقات</th><th>المنشئ</th></tr></thead><tbody>
        @forelse($expenses as $expense)<tr><td><p class="font-extrabold">{{ $expense->expense_number }}</p><p class="text-xs text-[var(--kok-muted)]">{{ $expense->expense_date->format('Y-m-d') }}</p></td><td>{{ $expense->category->name }}</td><td>{{ $expense->description }}</td><td dir="ltr">{{ number_format((float)$expense->amount,2) }} {{ $expense->currency }}</td><td>{{ $expense->payment_method->value }}</td><td><div class="flex flex-wrap gap-1">@forelse($expense->attachments as $attachment)<a href="{{ route('admin.expenses.attachments.download', $attachment) }}" class="kok-badge" target="_blank" rel="noopener">{{ Str::limit($attachment->original_name, 18) }}</a>@empty—@endforelse</div></td><td>{{ $expense->creator->name }}</td></tr>
        @empty<tr><td colspan="7"><x-empty-state title="لا توجد مصروفات" description="لا توجد سجلات ضمن عوامل التصفية الحالية."/></td></tr>@endforelse
    </tbody></table></div>{{ $expenses->links() }}
</div>
