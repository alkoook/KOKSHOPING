<?php

namespace App\Livewire\Admin\Expenses;

use App\Enums\DocumentStatus;
use App\Enums\PaymentMethod;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Services\AuditService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

class Index extends Component
{
    use WithFileUploads;
    use WithPagination;

    public string $search = '';

    public string $dateFrom = '';

    public string $dateTo = '';

    public ?int $categoryId = null;

    public string $expenseDate = '';

    public string $currency = 'USD';

    public string $amount = '';

    public string $paymentMethod = 'cash';

    public string $description = '';

    public string $notes = '';

    public bool $showForm = false;

    /** @var array<int, mixed> */
    public array $attachments = [];

    public function mount(): void
    {
        $this->dateFrom = now()->startOfMonth()->toDateString();
        $this->dateTo = now()->toDateString();
        $this->expenseDate = now()->toDateString();
    }

    public function save(AuditService $audit): void
    {
        abort_unless(auth()->user()->can('expenses.manage'), 403);
        $validated = $this->validate([
            'categoryId' => ['required', 'exists:expense_categories,id'], 'expenseDate' => ['required', 'date'],
            'currency' => ['required', 'string', 'size:3'], 'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'paymentMethod' => ['required', Rule::enum(PaymentMethod::class)], 'description' => ['required', 'string', 'max:255'], 'notes' => ['nullable', 'string', 'max:5000'],
            'attachments' => ['array', 'max:10'],
            'attachments.*' => ['file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240'],
        ]);
        $expense = Expense::query()->create([
            'expense_number' => 'EXP-'.now()->format('Ymd').'-'.Str::upper(Str::random(8)),
            'expense_category_id' => $validated['categoryId'], 'expense_date' => $validated['expenseDate'],
            'currency' => Str::upper($validated['currency']), 'amount' => $validated['amount'], 'payment_method' => $validated['paymentMethod'],
            'status' => DocumentStatus::Posted, 'description' => $validated['description'], 'notes' => $validated['notes'] ?: null, 'created_by' => auth()->id(),
        ]);
        foreach ($validated['attachments'] as $attachment) {
            $path = $attachment->store("expenses/{$expense->id}", 'local');
            $expense->attachments()->create([
                'disk' => 'local', 'path' => $path, 'original_name' => $attachment->getClientOriginalName(),
                'mime_type' => $attachment->getMimeType() ?: 'application/octet-stream', 'size' => $attachment->getSize(),
            ]);
        }
        $audit->record('expense.created', $expense, auth()->user(), newValues: $expense->only(['expense_number', 'expense_category_id', 'expense_date', 'currency', 'amount', 'payment_method', 'description']), request: request());
        $this->reset(['categoryId', 'amount', 'description', 'notes', 'attachments', 'showForm']);
        session()->flash('success', 'تم تسجيل المصروف.');
        $this->dispatch('kok-toast', type: 'success', message: 'تم تسجيل المصروف.');
    }

    public function render(): View
    {
        $query = Expense::query()->with(['category:id,name', 'creator:id,name', 'attachments:id,expense_id,original_name'])
            ->when($this->search !== '', fn ($query) => $query->where(fn ($query) => $query->where('expense_number', 'like', '%'.$this->search.'%')->orWhere('description', 'like', '%'.$this->search.'%')))
            ->when($this->dateFrom !== '', fn ($query) => $query->whereDate('expense_date', '>=', $this->dateFrom))
            ->when($this->dateTo !== '', fn ($query) => $query->whereDate('expense_date', '<=', $this->dateTo));
        $total = (clone $query)->sum('amount');
        $expenses = $query->latest('expense_date')->latest('id')->paginate(20);

        return view('livewire.admin.expenses.index', ['expenses' => $expenses, 'categories' => ExpenseCategory::query()->where('is_active', true)->orderBy('sort_order')->get(), 'methods' => PaymentMethod::cases(), 'pageTotal' => $total])
            ->layout('layouts.app', ['title' => 'المصروفات']);
    }
}
