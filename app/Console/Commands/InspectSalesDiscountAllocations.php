<?php

namespace App\Console\Commands;

use App\Enums\DocumentStatus;
use App\Enums\JournalEntryStatus;
use App\Models\SalesInvoiceDiscount;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

#[Signature('accounting:inspect-discount-allocations {--limit=50 : الحد الأقصى للنتائج المعروضة}')]
#[Description('فحص للقراءة فقط لتوزيعات خصومات فواتير المبيعات')]
class InspectSalesDiscountAllocations extends Command
{
    public function handle(): int
    {
        if (! in_array(config('kokshoping.installation'), ['branch1', 'branch2'], true)) {
            $this->error('هذا الفحص متاح على تثبيت الفرع فقط.');

            return self::FAILURE;
        }

        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        if ($limit === false) {
            $this->error('يجب أن يكون الحد بين 1 و1000.');

            return self::FAILURE;
        }

        foreach (['sales_invoice_discounts', 'sales_invoice_discount_allocations', 'sales_invoice_items', 'journal_entries'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->error('لا يمكن إجراء الفحص قبل اكتمال بنية قاعدة بيانات الفرع المطلوبة.');

                return self::FAILURE;
            }
        }

        $inspected = 0;
        $issues = 0;
        $morph = (new SalesInvoiceDiscount)->getMorphClass();
        DB::transaction(function () use ($limit, $morph, &$inspected, &$issues): void {
            DB::table('sales_invoice_discounts as discounts')
                ->leftJoin('journal_entries as entries', 'entries.id', '=', 'discounts.journal_entry_id')
                ->where('discounts.status', DocumentStatus::Posted->value)
                ->select('discounts.id', 'discounts.discount_number', 'discounts.sales_invoice_id', 'discounts.amount',
                    'entries.status as entry_status', 'entries.source_type as entry_source_type', 'entries.source_id as entry_source_id',
                    'entries.posting_type as entry_posting_type')
                ->orderBy('discounts.id')
                ->chunkById(200, function ($discounts) use ($limit, $morph, &$inspected, &$issues): void {
                    $allocations = DB::table('sales_invoice_discount_allocations as allocations')
                        ->leftJoin('sales_invoice_items as items', 'items.id', '=', 'allocations.sales_invoice_item_id')
                        ->whereIn('allocations.sales_invoice_discount_id', $discounts->pluck('id'))
                        ->select('allocations.sales_invoice_discount_id', 'allocations.amount', 'items.sales_invoice_id')
                        ->get()->groupBy('sales_invoice_discount_id');

                    foreach ($discounts as $discount) {
                        $inspected++;
                        $rows = $allocations->get($discount->id, collect());
                        $total = '0.0000';
                        $wrongInvoice = false;
                        foreach ($rows as $row) {
                            $total = bcadd($total, (string) $row->amount, 4);
                            $wrongInvoice = $wrongInvoice || (string) $row->sales_invoice_id !== (string) $discount->sales_invoice_id;
                        }
                        $reasons = [];
                        if ($rows->isEmpty()) {
                            $reasons[] = 'التوزيع غير موجود';
                        } elseif ($wrongInvoice || bccomp($total, (string) $discount->amount, 4) !== 0) {
                            $reasons[] = 'التوزيع غير مطابق';
                        }
                        if ($discount->entry_status !== JournalEntryStatus::Posted->value || $discount->entry_source_type !== $morph
                            || (string) $discount->entry_source_id !== (string) $discount->id || $discount->entry_posting_type !== 'sales_invoice.discount_credit_note') {
                            $reasons[] = 'قيد الخصم غير مطابق';
                        }
                        if ($reasons !== []) {
                            $issues++;
                            if ($issues <= $limit) {
                                $this->line($discount->discount_number.' (#'.$discount->id.'): '.implode('؛ ', $reasons));
                            }
                        }
                    }
                }, 'discounts.id', 'id');
        });

        $this->line('الخصومات المفحوصة: '.$inspected.'؛ الحالات التي تحتاج مراجعة: '.$issues.'.');
        $this->line('الفحص لا يغيّر السجلات ولا يثبت صحة التسوية المحاسبية الكاملة.');

        return $issues === 0 ? self::SUCCESS : self::FAILURE;
    }
}
