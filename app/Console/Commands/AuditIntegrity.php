<?php

namespace App\Console\Commands;

use App\Enums\ControlAccountPurpose;
use App\Models\DeliveryCompanyCollection;
use App\Models\OpenItem;
use App\Models\Order;
use App\Models\PurchaseInvoice;
use App\Models\SalesInvoice;
use App\Models\User;
use App\Services\CurrencyConversionService;
use App\Services\PaymentService;
use App\Services\StorefrontPaymentService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

#[Signature('kokilo:audit-integrity {--actor= : معرّف مستخدم مخول بالتقارير والتدقيق} {--json : إخراج JSON} {--limit=500 : أقصى عدد تفاصيل مع استمرار العد الكامل}')]
#[Description('تدقيق قرائي لتناسق المخزون والدفاتر والمدفوعات دون إصلاح أو إرسال إشعارات')]
class AuditIntegrity extends Command
{
    private array $findings = [];

    private array $counts = [];

    private int $limit = 500;

    public function handle(PaymentService $payments): int
    {
        $actor = ctype_digit((string) $this->option('actor')) ? User::find((int) $this->option('actor')) : null;
        if (! in_array(config('kokshoping.installation'), ['branch1', 'branch2'], true)
            || $actor === null || ! $actor->is_active || ! $this->authorized($actor, 'reports.view') || ! $this->authorized($actor, 'audit.view')) {
            $this->error('يلزم مستخدم نشط بصلاحيتي عرض التقارير والتدقيق في منشأة تشغيلية.');

            return self::FAILURE;
        }
        if (! ctype_digit((string) $this->option('limit')) || (int) $this->option('limit') < 1 || (int) $this->option('limit') > 5000) {
            $this->error('حد التفاصيل يجب أن يكون بين 1 و5000.');

            return self::FAILURE;
        }
        $this->limit = (int) $this->option('limit');
        $this->findings = $this->counts = [];
        DB::transaction(function () use ($payments): void {
            $this->inventory();
            $this->ledgers();
            $this->externalPayments();
            $this->invoices($payments);
        });
        $confirmed = array_sum(array_column($this->counts, 'confirmed'));
        $review = array_sum(array_column($this->counts, 'review'));
        $result = ['read_only' => true, 'confirmed_count' => $confirmed, 'review_count' => $review,
            'details_truncated' => $confirmed + $review > count($this->findings), 'counts' => $this->counts, 'findings' => $this->findings];
        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        } else {
            $this->info("نتيجة التدقيق القرائي: {$confirmed} اختلافاً مؤكداً، {$review} حالة تحتاج مراجعة. لا تغييرات ولا إشعارات.");
            $this->table(['رمز الفحص', 'معرّف المستند', 'الفرق', 'التصنيف'], array_map(fn (array $row): array => [$row['check'], $row['document_id'], $row['difference'], $row['classification'] === 'confirmed' ? 'اختلاف مؤكد' : 'مراجعة يدوية'], $this->findings));
            if ($result['details_truncated']) {
                $this->warn('اقتُصرت التفاصيل على الحد المحدد؛ الأعداد تشمل جميع النتائج.');
            }
        }

        return $confirmed > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function authorized(User $actor, string $permission): bool
    {
        return $actor->permissions()->where('name', $permission)->where('guard_name', 'web')->exists()
            || $actor->roles()->where('guard_name', 'web')->where(fn ($query) => $query->where('name', 'Super Admin')->orWhereHas('permissions', fn ($query) => $query->where('name', $permission)->where('guard_name', 'web')))->exists();
    }

    private function inventory(): void
    {
        $this->scan('مخزون متاح سالب', DB::table('inventory_levels')->selectRaw('id, quantity - reserved_quantity difference')->whereColumn('quantity', '<', 'reserved_quantity'));
        $layers = DB::table('inventory_cost_layers')->selectRaw('warehouse_id, product_variant_id, SUM(remaining_quantity) quantity, SUM(remaining_functional_value) value')->groupBy('warehouse_id', 'product_variant_id');
        $this->scan('كمية طبقات FIFO', DB::table('inventory_levels as levels')->leftJoinSub($layers, 'layers', fn ($join) => $join->on('layers.warehouse_id', '=', 'levels.warehouse_id')->on('layers.product_variant_id', '=', 'levels.product_variant_id'))
            ->whereNotNull('levels.valuation_quantity')->whereRaw('levels.valuation_quantity <> COALESCE(layers.quantity, 0) OR levels.quantity <> levels.valuation_quantity')
            ->selectRaw('levels.id, levels.valuation_quantity - COALESCE(layers.quantity, 0) difference'));
        $this->scan('قيمة طبقات FIFO', DB::table('inventory_levels as levels')->leftJoinSub(clone $layers, 'layers', fn ($join) => $join->on('layers.warehouse_id', '=', 'levels.warehouse_id')->on('layers.product_variant_id', '=', 'levels.product_variant_id'))
            ->whereNotNull('levels.valuation_value')->whereRaw('levels.valuation_value <> COALESCE(layers.value, 0)')->selectRaw('levels.id, levels.valuation_value - COALESCE(layers.value, 0) difference'));
        $this->scan('مخزون غير مقوم', DB::table('inventory_levels')->where('quantity', '!=', 0)->whereNull('valuation_quantity')->selectRaw('id, quantity difference'), 'review');
        $reservations = DB::table('order_items as items')->join('orders', 'orders.id', '=', 'items.order_id')
            ->whereIn('orders.status', ['pending', 'confirmed', 'processing', 'shipped', 'failed_delivery'])
            ->selectRaw('orders.source_warehouse_id warehouse_id, items.product_variant_id, SUM(items.quantity) quantity')->groupBy('orders.source_warehouse_id', 'items.product_variant_id');
        $this->scan('مطابقة الحجز والطلبات', DB::table('inventory_levels as levels')->leftJoinSub($reservations, 'orders', fn ($join) => $join->on('orders.warehouse_id', '=', 'levels.warehouse_id')->on('orders.product_variant_id', '=', 'levels.product_variant_id'))
            ->whereRaw('levels.reserved_quantity <> COALESCE(orders.quantity, 0)')->selectRaw('levels.id, levels.reserved_quantity - COALESCE(orders.quantity, 0) difference'), 'review');
        $this->scan('مرجع حجز محذوف', DB::table('inventory_levels as levels')->leftJoin('product_variants as variants', 'variants.id', '=', 'levels.product_variant_id')->leftJoin('products', 'products.id', '=', 'variants.product_id')
            ->where('levels.reserved_quantity', '>', 0)->where(fn ($query) => $query->whereNull('variants.id')->orWhereNotNull('variants.deleted_at')->orWhereNull('products.id')->orWhereNotNull('products.deleted_at'))
            ->selectRaw('levels.id, levels.reserved_quantity difference'));
    }

    private function ledgers(): void
    {
        $this->scan('قيد غير متوازن', DB::table('journal_entries as entries')->leftJoin('journal_entry_lines as lines', 'lines.journal_entry_id', '=', 'entries.id')
            ->where('entries.status', 'posted')->selectRaw('entries.id, COALESCE(SUM(lines.debit - lines.credit), 0) difference')->groupBy('entries.id')
            ->havingRaw('COUNT(lines.id) = 0 OR SUM(lines.debit - lines.credit) <> 0'));
        $movements = DB::table('treasury_movements')->where('status', 'posted')->selectRaw("treasury_account_id, SUM(CASE WHEN direction = 'in' THEN normalized_amount ELSE -normalized_amount END) amount")->groupBy('treasury_account_id');
        $this->scan('رصيد الخزينة والحركات', DB::table('treasury_accounts as accounts')->leftJoinSub($movements, 'movements', 'movements.treasury_account_id', '=', 'accounts.id')
            ->whereRaw('accounts.balance <> COALESCE(movements.amount, 0)')->selectRaw('accounts.id, accounts.balance - COALESCE(movements.amount, 0) difference'));
        $ledger = DB::table('journal_entry_lines as lines')->join('journal_entries as entries', 'entries.id', '=', 'lines.journal_entry_id')->where('entries.status', 'posted')
            ->selectRaw('lines.account_id, SUM(lines.debit-lines.credit) balance')->groupBy('lines.account_id');
        $this->scan('رصيد الخزينة الوظيفي والأستاذ', DB::table('treasury_accounts as accounts')->leftJoinSub($ledger, 'ledger', 'ledger.account_id', '=', 'accounts.ledger_account_id')
            ->whereRaw('accounts.functional_balance <> COALESCE(ledger.balance, 0)')->selectRaw('accounts.id, accounts.functional_balance - COALESCE(ledger.balance, 0) difference'));
        $this->scan('خزينة مرتبطة بحساب رقابي آخر', DB::table('treasury_accounts as accounts')->join('accounting_control_accounts as mappings', 'mappings.account_id', '=', 'accounts.ledger_account_id')->selectRaw('accounts.id, 0 difference'));
        $this->scan('خزينة مرتبطة بغرض مالي', DB::table('treasury_accounts as accounts')->join('accounting_account_mappings as mappings', 'mappings.account_id', '=', 'accounts.ledger_account_id')->selectRaw('accounts.id, 0 difference'));
        $functional = DB::table('accounting_configurations')->where('singleton_key', 1)->value('functional_currency_code');
        $inventoryAccount = DB::table('accounting_control_accounts')->where('purpose', ControlAccountPurpose::InventoryAsset->value)->value('account_id');
        if ($inventoryAccount === null || $functional === null) {
            $this->finding('تعذر مطابقة المخزون بالأستاذ لغياب التهيئة', 0, '0.0000', 'review');
        } else {
            $valuation = (string) DB::table('inventory_levels')->where('valuation_currency_code', $functional)->sum('valuation_value');
            $ledger = (string) DB::table('journal_entry_lines as lines')->join('journal_entries as entries', 'entries.id', '=', 'lines.journal_entry_id')->where('entries.status', 'posted')
                ->where('lines.account_id', $inventoryAccount)->where('entries.functional_currency_code', $functional)->selectRaw('COALESCE(SUM(lines.debit - lines.credit), 0) balance')->value('balance');
            if (bccomp($valuation, $ledger, 4) !== 0) {
                $this->finding('قيمة المخزون والأستاذ', (int) $inventoryAccount, bcsub($valuation, $ledger, 4));
            }
        }
    }

    private function externalPayments(): void
    {
        $claimedReferences = [];
        DB::table('verified_external_payment_references as claims')->join('payment_attempts as attempts', 'attempts.id', '=', 'claims.payment_attempt_id')
            ->where('claims.provider', 'sham_cash')->where('attempts.status', 'verified')->where('attempts.method', 'sham_cash')
            ->orderBy('attempts.id')->select(['claims.account_scope', 'attempts.id', 'attempts.reference'])->cursor()->each(function ($attempt) use (&$claimedReferences): void {
                $reference = StorefrontPaymentService::normalizedReference((string) $attempt->reference);
                if ($reference === '') {
                    return;
                }

                $scopeKey = hash('sha256', $attempt->account_scope."\0".$reference);
                $claimedReferences[$scopeKey][] = (int) $attempt->id;
            });
        foreach ($claimedReferences as $attemptIds) {
            if (count($attemptIds) > 1) {
                $this->finding('مرجع تحويل معتمد مكرر', min($attemptIds), bcadd((string) (count($attemptIds) - 1), '0', 4));
            }
        }

        $legacyReferences = [];
        DB::table('payment_attempts as attempts')->where('attempts.status', 'verified')->where('attempts.method', 'sham_cash')
            ->whereNotNull('attempts.reference')->whereNotExists(fn ($query) => $query->selectRaw('1')
            ->from('verified_external_payment_references as references')->whereColumn('references.payment_attempt_id', 'attempts.id'))
            ->orderBy('attempts.id')->select(['attempts.id', 'attempts.reference'])->cursor()->each(function ($attempt) use (&$legacyReferences): void {
                $reference = StorefrontPaymentService::normalizedReference((string) $attempt->reference);
                if ($reference === '') {
                    return;
                }

                $legacyReferences[$reference][] = (int) $attempt->id;
            });
        foreach ($legacyReferences as $attemptIds) {
            if (count($attemptIds) > 1) {
                $this->finding('مراجع ShamCash تاريخية غير محددة الوجهة', min($attemptIds), bcadd((string) (count($attemptIds) - 1), '0', 4), 'review');
            }
        }
        if (Schema::hasColumn('payments', 'refunded_settlement_payment_id')) {
            $this->scan('مقدم مرتجع قابل للتخصيص', DB::table('payments as refunds')->join('settlement_payments as settlements', 'settlements.id', '=', 'refunds.refunded_settlement_payment_id')
                ->where(fn ($query) => $query->where('settlements.unapplied_amount', '!=', 0)->orWhere('settlements.unapplied_functional_amount', '!=', 0)->orWhereIn('settlements.status', ['posted', 'partially_applied']))
                ->selectRaw('refunds.id, settlements.unapplied_amount difference'));
            $this->scan('استرداد مقدم تاريخي دون ربط', DB::table('payments as payments')->join('orders', fn ($join) => $join->on('orders.id', '=', 'payments.payable_id')->where('payments.payable_type', (new Order)->getMorphClass()))
                ->where('payments.direction', 'outgoing')->where('payments.method', 'sham_cash')->where('orders.payment_status', 'refunded')->whereNull('payments.refunded_settlement_payment_id')->selectRaw('payments.id, payments.amount difference'), 'review');
        }
        $this->scan('ذمة سالبة أو تتجاوز أصلها', DB::table('open_items')->where(fn ($query) => $query->where('outstanding_amount', '<', 0)->orWhereColumn('outstanding_amount', '>', 'normalized_amount'))->selectRaw('id, outstanding_amount difference'));
    }

    private function invoices(PaymentService $payments): void
    {
        foreach ([SalesInvoice::class, PurchaseInvoice::class] as $model) {
            $model::query()->where('status', 'posted')->orderBy('id')->chunkById(100, function ($invoices) use ($payments): void {
                foreach ($invoices as $invoice) {
                    $item = OpenItem::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->first();
                    if ($item === null) {
                        $this->finding('فاتورة دون ذمة موثقة', $invoice->id, '0.0000', 'review');

                        continue;
                    }
                    try {
                        $payments->assertInvoiceProjection($invoice, $item);
                    } catch (\DomainException) {
                        $this->finding('إسقاط الفاتورة والذمة', $invoice->id, (string) $item->outstanding_amount);
                    }
                    $allocated = (string) $item->allocations()->where('status', 'posted')->sum('document_amount');
                    if ($invoice instanceof SalesInvoice) {
                        $allocated = bcadd($allocated, (string) DeliveryCompanyCollection::query()->where('sales_invoice_id', $invoice->id)->sum('normalized_amount'), 4);
                    }
                    $paid = $invoice->currency === 'SYP' && $invoice->syp_denomination?->value === 'old'
                        ? bcdiv((string) $invoice->paid_total, CurrencyConversionService::SYP_OLD_TO_NEW_RATIO, 4) : (string) $invoice->paid_total;
                    if (bccomp($allocated, $paid, 4) !== 0) {
                        $this->finding('مقبوض الفاتورة والتخصيصات', $invoice->id, bcsub($paid, $allocated, 4));
                    }
                }
            });
        }
        $this->scan('طلب مسلم دون فاتورة مرحلة', DB::table('orders')->where('status', 'delivered')->whereNotExists(fn ($query) => $query->selectRaw('1')->from('sales_invoices')->whereColumn('sales_invoices.order_id', 'orders.id')->where('sales_invoices.status', 'posted'))->selectRaw('orders.id, 0 difference'));
        $this->scan('أكثر من فاتورة للطلب', DB::table('sales_invoices')->whereNotNull('order_id')->selectRaw('order_id id, COUNT(*) - 1 difference')->groupBy('order_id')->havingRaw('COUNT(*) > 1'));
        $this->scan('حالة دفع الطلب والفاتورة', DB::table('orders')->join('sales_invoices as invoices', 'invoices.order_id', '=', 'orders.id')->where('invoices.status', 'posted')->whereColumn('orders.payment_status', '!=', 'invoices.payment_status')->selectRaw('orders.id, 0 difference'));
    }

    private function scan(string $check, Builder $query, string $classification = 'confirmed'): void
    {
        DB::query()->fromSub($query, 'findings')->orderBy('id')->chunkById(200, function ($rows) use ($check, $classification): void {
            foreach ($rows as $row) {
                $this->finding($check, (int) $row->id, bcadd((string) $row->difference, '0', 4), $classification);
            }
        });
    }

    private function finding(string $check, int $id, string $difference, string $classification = 'confirmed'): void
    {
        $this->counts[$check] ??= ['confirmed' => 0, 'review' => 0];
        $this->counts[$check][$classification]++;
        if (count($this->findings) < $this->limit) {
            $this->findings[] = ['check' => $check, 'document_id' => $id, 'difference' => $difference, 'classification' => $classification];
        }
    }
}
