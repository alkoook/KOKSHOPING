<?php

namespace App\Services;

use App\Enums\AccountingReadinessStatus;
use App\Enums\ControlAccountPurpose;
use App\Enums\ExchangeRateType;
use App\Enums\FinancialAccountPurpose;
use App\Enums\FinancialPeriodStatus;
use App\Models\AccountingConfiguration;
use App\Models\Currency;
use App\Models\FinancialPeriod;
use App\Models\JournalEntry;
use App\Models\TreasuryAccount;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;

class FinancialReadinessService
{
    public function __construct(
        private AccountingAccountMappingService $mappings,
        private ExchangeRateService $exchangeRates,
    ) {}

    /**
     * @return array{
     *     status:string,
     *     operation:string,
     *     entry_date:string,
     *     functional_currency:?string,
     *     missing_configuration:list<string>,
     *     reasons:list<string>,
     *     business_decisions:list<string>,
     *     next_actions:list<string>
     * }
     */
    public function assess(
        string $operation,
        string $entryDate,
        ?string $currencyCode = null,
        ?User $actor = null,
        string $taxAmount = '0',
        ?TreasuryAccount $treasuryAccount = null,
        bool $supplierSourced = false,
        bool $includesShipping = false,
    ): array {
        $missing = [];
        $reasons = [];
        $decisions = [];
        $actions = [];
        $configuration = AccountingConfiguration::query()->where('singleton_key', 1)->first();
        $functionalCurrency = $configuration?->functional_currency_code;

        if (! preg_match('/^\d+(\.\d{1,4})?$/', $taxAmount)) {
            throw new DomainException('Tax amounts must be non-negative decimal values with at most four decimal places.');
        }

        if ($configuration === null) {
            $missing[] = 'العملة الوظيفية غير معتمدة صراحةً.';
            $reasons[] = 'قيمة USD المقترحة في الإعدادات ليست اعتماداً محاسبياً.';
            $actions[] = 'اختر العملة الوظيفية واحفظها بصلاحية إدارة إعدادات المحاسبة.';
        } elseif (! Currency::query()->whereKey($functionalCurrency)->where('is_active', true)->exists()) {
            $missing[] = 'العملة الوظيفية غير موجودة أو غير نشطة.';
            $actions[] = 'اختر عملة مهيأة ونشطة من قائمة العملات.';
        } elseif ($configuration->activated_at === null) {
            $missing[] = 'المحاسبة غير مفعلة صراحةً.';
            $reasons[] = 'العملة الوظيفية مضبوطة لكن المحاسبة لم تُفعّل بعد.';
            $actions[] = 'فعّل المحاسبة صراحةً من صفحة إعداد المحاسبة؛ هذا الفحص لا يفعّلها ولا يقفل العملة.';

            if (JournalEntry::query()->whereNotNull('posted_at')->exists()) {
                $missing[] = 'توجد قيود مرحلة قبل تسجيل تفعيل صريح.';
                $reasons[] = 'يلزم التحقق من العملة الوظيفية التاريخية وسلامة الأرصدة قبل اعتماد التهيئة الحالية.';
                $actions[] = 'راجع السجلات المحاسبية التاريخية واعتمد قرار العملة قبل أي تفعيل يدوي.';
            }
        }

        $requirements = $this->operationRequirements($operation);

        if ($requirements === null) {
            $missing[] = 'نوع العملية المالية غير مدعوم في فحص الجاهزية.';
            $actions[] = 'أضف العملية إلى قائمة متطلباتها بعد اعتماد قواعدها المحاسبية.';
        } else {
            $availableMappings = collect($this->mappings->overview())->keyBy('purpose');

            if ($operation === 'sales_invoice' && $includesShipping) {
                $requirements['mappings'][] = FinancialAccountPurpose::ShippingRevenue;
            }

            foreach ($requirements['mappings'] as $purpose) {
                $mapping = $availableMappings->get($purpose->value);

                if ($mapping === null || $mapping['account'] === null) {
                    $label = $mapping['label'] ?? $purpose->label();
                    $missing[] = 'ربط الحساب المطلوب: '.$label;

                    continue;
                }

                if ($mapping['status'] !== 'valid') {
                    $missing[] = 'ربط حساب غير صالح: '.$mapping['label'];
                    array_push($reasons, ...$mapping['errors']);
                }
            }

            $date = $this->parseDate($entryDate);

            if ($date === null) {
                $missing[] = 'تاريخ القيد غير صالح؛ الصيغة المطلوبة YYYY-MM-DD.';
            } else {
                $periods = FinancialPeriod::query()
                    ->whereDate('starts_on', '<=', $date->toDateString())
                    ->whereDate('ends_on', '>=', $date->toDateString())
                    ->get();

                if ($periods->count() !== 1) {
                    $missing[] = 'لا توجد فترة مالية واحدة صالحة تغطي التاريخ.';
                } elseif ($periods->first()->status === FinancialPeriodStatus::Closed) {
                    $missing[] = 'الفترة المالية مغلقة.';
                } elseif ($periods->first()->status === FinancialPeriodStatus::SoftClosed && ! ($actor?->can('accounting.periods.override') ?? false)) {
                    $missing[] = 'الفترة مغلقة مبدئياً وتتطلب صلاحية التجاوز.';
                }
            }

            if ($currencyCode === null || $currencyCode === '') {
                $missing[] = 'عملة المعاملة غير محددة.';
            } elseif (! Currency::query()->whereKey(strtoupper($currencyCode))->where('is_active', true)->exists()) {
                $missing[] = 'عملة المعاملة غير مهيأة أو غير نشطة.';
            } elseif ($functionalCurrency !== null && strtoupper($currencyCode) !== $functionalCurrency) {
                if ($date === null) {
                    $missing[] = 'لا يمكن اختيار سعر صرف دون تاريخ قيد صالح.';
                } else {
                    try {
                        $this->exchangeRates->effectiveRate(strtoupper($currencyCode), $functionalCurrency, ExchangeRateType::Accounting, $date->toDateString());
                    } catch (DomainException) {
                        $missing[] = 'لا يوجد سعر محاسبي نافذ بالاتجاه الصحيح لتاريخ العملية.';
                    }
                }
            }

            if (bccomp($taxAmount, '0', 4) > 0) {
                $taxPurpose = $operation === 'purchase_invoice'
                    ? ControlAccountPurpose::RecoverablePurchaseTax
                    : ControlAccountPurpose::SalesTaxPayable;
                $taxMapping = $availableMappings->get($taxPurpose->value);

                if ($taxMapping === null || $taxMapping['account'] === null || $taxMapping['status'] !== 'valid') {
                    $missing[] = 'ربط ضريبي صالح مطلوب لهذه العملية.';
                }

                $decisions[] = 'اعتماد المعالجة القانونية للضريبة قبل ترحيل أي مبلغ ضريبي؛ tax_total الحالي لا يثبت طبيعتها القانونية.';
            }

            if ($operation === 'purchase_invoice' && $includesShipping) {
                $decisions[] = 'اعتماد تصنيف مصاريف الشحن بين تكلفة اقتناء المخزون والمصروف قبل ترحيل فاتورة الشراء.';
                $actions[] = 'حدد سياسة محاسبية وحساباً معتمداً لمصاريف الشحن قبل ترحيل الفاتورة.';
            }

            if ($requirements['treasury']) {
                if ($treasuryAccount === null) {
                    $exists = $currencyCode === null ? false : TreasuryAccount::query()
                        ->where('currency_code', strtoupper($currencyCode))
                        ->where('is_active', true)
                        ->exists();

                    if (! $exists) {
                        $missing[] = 'لا يوجد حساب خزينة نشط بعملة العملية.';
                    } else {
                        $missing[] = 'يجب تحديد حساب الخزينة الذي ستتم عليه الحركة.';
                    }
                } elseif (! $treasuryAccount->is_active || ($currencyCode !== null && $treasuryAccount->currency_code !== strtoupper($currencyCode))) {
                    $missing[] = 'حساب الخزينة غير نشط أو عملته لا تطابق عملة العملية.';
                }
            }
        }

        if ($supplierSourced) {
            $decisions[] = 'اعتماد صفة المنصة (أصيل/وكيل) ونقطة انتقال ملكية/السيطرة على البضاعة الموردة.';
        }

        $status = $missing !== []
            ? AccountingReadinessStatus::NotReady
            : ($decisions !== [] ? AccountingReadinessStatus::BusinessDecisionRequired : AccountingReadinessStatus::Ready);

        if ($missing !== []) {
            $actions[] = 'استكمل الإعدادات الناقصة ثم أعد فحص الجاهزية.';
        }

        return [
            'status' => $status->value,
            'operation' => $operation,
            'entry_date' => $entryDate,
            'functional_currency' => $functionalCurrency,
            'missing_configuration' => array_values(array_unique($missing)),
            'reasons' => array_values(array_unique($reasons)),
            'business_decisions' => array_values(array_unique($decisions)),
            'next_actions' => array_values(array_unique($actions)),
        ];
    }

    /** @return array{mappings:list<ControlAccountPurpose|FinancialAccountPurpose>,treasury:bool}|null */
    private function operationRequirements(string $operation): ?array
    {
        return match ($operation) {
            'sales_invoice' => ['mappings' => [ControlAccountPurpose::Receivables, FinancialAccountPurpose::ProductSalesRevenue, FinancialAccountPurpose::CostOfGoodsSold, ControlAccountPurpose::InventoryAsset], 'treasury' => false],
            'purchase_invoice' => ['mappings' => [ControlAccountPurpose::Payables, ControlAccountPurpose::InventoryAsset], 'treasury' => false],
            'goods_receipt' => ['mappings' => [ControlAccountPurpose::InventoryAsset, ControlAccountPurpose::GoodsReceivedNotInvoiced], 'treasury' => false],
            'customer_receipt', 'customer_advance' => ['mappings' => [ControlAccountPurpose::CustomerAdvances], 'treasury' => true],
            'customer_settlement' => ['mappings' => [ControlAccountPurpose::Receivables, ControlAccountPurpose::CustomerAdvances], 'treasury' => true],
            'supplier_payment' => ['mappings' => [ControlAccountPurpose::Payables, ControlAccountPurpose::SupplierAdvances], 'treasury' => true],
            'supplier_advance' => ['mappings' => [ControlAccountPurpose::SupplierAdvances], 'treasury' => true],
            'expense' => ['mappings' => [FinancialAccountPurpose::OperatingExpenses], 'treasury' => true],
            'sales_return' => ['mappings' => [FinancialAccountPurpose::SalesReturnsAndAllowances, ControlAccountPurpose::CustomerRefundsPayable], 'treasury' => false],
            'purchase_return' => ['mappings' => [ControlAccountPurpose::Payables, ControlAccountPurpose::InventoryAsset], 'treasury' => false],
            'storefront_delivery' => ['mappings' => [ControlAccountPurpose::Receivables, FinancialAccountPurpose::ProductSalesRevenue, FinancialAccountPurpose::CostOfGoodsSold, ControlAccountPurpose::InventoryAsset], 'treasury' => false],
            'third_party_receipt' => ['mappings' => [ControlAccountPurpose::ThirdPartyFunds], 'treasury' => true],
            default => null,
        };
    }

    private function parseDate(string $date): ?CarbonImmutable
    {
        try {
            $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $date);
        } catch (\Throwable) {
            return null;
        }

        return $parsed !== false && $parsed->toDateString() === $date ? $parsed : null;
    }
}
