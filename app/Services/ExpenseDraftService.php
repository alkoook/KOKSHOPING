<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Enums\PaymentMethod;
use App\Enums\SypDenomination;
use App\Models\Currency;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Supplier;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class ExpenseDraftService
{
    public function __construct(private AuditService $audit) {}

    /**
     * @param  array{category_id:int, expense_date:string, currency:string, amount:string, payment_method:PaymentMethod, description:string, notes:?string, syp_denomination?:?SypDenomination, supplier_id?:?int}  $data
     * @param  array<int, mixed>  $attachments
     */
    public function create(array $data, array $attachments, User $actor, string $requestKey): Expense
    {
        if (! $actor->can('expenses.manage')) {
            throw new DomainException('لا تملك صلاحية إنشاء مسودة مصروف.');
        }

        if (! Str::isUuid($requestKey)) {
            throw new DomainException('مفتاح طلب المصروف غير صالح.');
        }

        $existing = Expense::query()->where('request_key', $requestKey)->first();

        if ($existing !== null) {
            if ($existing->expense_category_id !== $data['category_id']
                || $existing->expense_date->toDateString() !== $data['expense_date']
                || $existing->currency !== strtoupper($data['currency'])
                || bccomp((string) $existing->amount, $data['amount'], 4) !== 0
                || $existing->payment_method !== $data['payment_method']
                || $existing->syp_denomination !== ($data['syp_denomination'] ?? null)
                || $existing->supplier_id !== ($data['supplier_id'] ?? null)
                || $existing->description !== $data['description']
                || $existing->notes !== $data['notes']) {
                throw new DomainException('استُخدم مفتاح طلب المصروف لبيانات مختلفة.');
            }

            return $existing;
        }

        $currency = strtoupper($data['currency']);
        $denomination = SypDenomination::forCurrentOperation($currency, $data['syp_denomination'] ?? null);

        if (! ExpenseCategory::query()->whereKey($data['category_id'])->where('is_active', true)->exists()
            || ! Currency::query()->whereKey($currency)->where('is_active', true)->exists()
            || ($currency === 'SYP' && ! $denomination instanceof SypDenomination)
            || ($currency !== 'SYP' && $denomination !== null)
            || ($data['payment_method'] === PaymentMethod::Credit && ! Supplier::query()->whereKey($data['supplier_id'] ?? null)->exists())
            || ($data['payment_method'] !== PaymentMethod::Credit && isset($data['supplier_id']))
            || bccomp($data['amount'], '0', 4) <= 0) {
            throw new DomainException('تصنيف المصروف أو عملته أو مبلغه غير صالح.');
        }

        $storedPaths = [];

        try {
            return DB::transaction(function () use ($data, $attachments, $actor, $requestKey, $currency, $denomination, &$storedPaths): Expense {
                $expense = Expense::query()->create([
                    'expense_number' => 'EXP-'.now()->format('Ymd').'-'.Str::upper(Str::random(8)),
                    'request_key' => $requestKey,
                    'expense_category_id' => $data['category_id'],
                    'expense_date' => $data['expense_date'],
                    'currency' => $currency,
                    'syp_denomination' => $denomination,
                    'amount' => $data['amount'],
                    'payment_method' => $data['payment_method'],
                    'supplier_id' => $data['supplier_id'] ?? null,
                    'status' => DocumentStatus::Draft,
                    'description' => $data['description'],
                    'notes' => $data['notes'],
                    'created_by' => $actor->id,
                ]);

                foreach ($attachments as $attachment) {
                    $path = $attachment->store("expenses/{$expense->id}", 'local');

                    if (! is_string($path)) {
                        throw new DomainException('تعذر حفظ مرفق المصروف.');
                    }

                    $storedPaths[] = $path;
                    $expense->attachments()->create([
                        'disk' => 'local',
                        'path' => $path,
                        'original_name' => $attachment->getClientOriginalName(),
                        'mime_type' => $attachment->getMimeType() ?: 'application/octet-stream',
                        'size' => $attachment->getSize(),
                    ]);
                }

                $this->audit->record('expense.draft_created', $expense, $actor, newValues: $expense->only(['expense_number', 'expense_category_id', 'expense_date', 'currency', 'amount', 'description']), request: request());

                return $expense;
            });
        } catch (Throwable $exception) {
            if ($storedPaths !== []) {
                Storage::disk('local')->delete($storedPaths);
            }

            throw $exception;
        }
    }
}
