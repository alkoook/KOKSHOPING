<div class="space-y-6" wire:poll.10s>
    <x-page-header title="المهام الخلفية" description="تابع تصدير التقارير وتنزيل الملفات عند اكتمالها." />
    @can('reports.view')<form wire:submit="requestExport" class="kok-card grid gap-4 p-5 sm:grid-cols-2 xl:grid-cols-6">
        <label class="kok-field"><span class="kok-label">التقرير</span><select wire:model="kind" class="kok-input"><option value="sales">فواتير المبيعات</option><option value="trial_balance">ميزان المراجعة</option><option value="income_statement">قائمة الدخل</option><option value="balance_sheet">الميزانية العمومية</option><option value="cash_flow">التدفقات النقدية</option><option value="aging">أعمار الذمم</option></select></label>
        <label class="kok-field"><span class="kok-label">من</span><input type="date" wire:model="dateFrom" class="kok-input"></label>
        <label class="kok-field"><span class="kok-label">إلى</span><input type="date" wire:model="dateTo" class="kok-input"></label>
        <label class="kok-field"><span class="kok-label">العملة</span><input wire:model="currency" maxlength="3" class="kok-input" dir="ltr"></label>
        <label class="kok-field"><span class="kok-label">الصيغة</span><select wire:model="format" class="kok-input"><option value="xlsx">Excel XLSX</option><option value="pdf">PDF</option></select></label>
        <button type="submit" class="kok-btn kok-btn-primary self-end">إنشاء التقرير</button>
        @error('kind') <p class="text-red-700">{{ $message }}</p> @enderror
        @error('dateFrom') <p class="text-red-700">{{ $message }}</p> @enderror
        @error('dateTo') <p class="text-red-700">{{ $message }}</p> @enderror
        @error('currency') <p class="text-red-700">{{ $message }}</p> @enderror
    </form>@endcan
    <section class="kok-table-wrap overflow-x-auto">
        <table class="kok-table min-w-[640px]"><thead><tr><th>التقرير</th><th>تاريخ الطلب</th><th>الحالة</th><th>التقدم</th><th>الإجراء</th></tr></thead><tbody>
            @forelse($tasks as $task)
                <tr wire:key="task-{{ $task->id }}"><td>{{ $task->displayKind() }} <span dir="ltr">{{ strtoupper($task->format) }}</span></td><td>{{ $task->created_at->format('Y-m-d H:i') }}</td><td>{{ match($task->status) { 'completed' => 'مكتمل', 'running' => 'قيد التنفيذ', 'failed' => 'فشل', default => 'في الانتظار' } }} @if($task->error_message)<span class="block text-xs text-red-700">{{ trans('interface.errors.task_failed', [], 'ar') }}</span>@endif</td><td><progress value="{{ $task->progress }}" max="100" aria-label="تقدم المهمة"></progress> {{ $task->progress }}٪</td><td>@if($task->status === 'completed' && $task->file_path)<a class="kok-btn kok-btn-secondary" href="{{ route('admin.background-tasks.download', $task) }}">تنزيل</a>@elseif($task->status === 'completed')<span>انتهت صلاحية الملف</span>@elseif($task->status === 'failed')<button class="kok-btn kok-btn-secondary" wire:click="retry({{ $task->id }})">إعادة المحاولة</button>@endif</td></tr>
            @empty <tr><td colspan="5">لا توجد مهام بعد.</td></tr> @endforelse
        </tbody></table>
    </section>
</div>
