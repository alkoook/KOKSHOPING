<?php

namespace App\Enums;

enum FinancialAccountPurpose: string
{
    case ProductSalesRevenue = 'product_sales_revenue';
    case ShippingRevenue = 'shipping_revenue';
    case SalesReturnsAndAllowances = 'sales_returns_and_allowances';
    case CostOfGoodsSold = 'cost_of_goods_sold';
    case OperatingExpenses = 'operating_expenses';
    case PurchaseRelatedExpenses = 'purchase_related_expenses';
    case PaymentProcessingExpenses = 'payment_processing_expenses';
    case InventoryLossesAndAdjustments = 'inventory_losses_and_adjustments';
    case UnrealizedFxGain = 'unrealized_fx_gain';
    case UnrealizedFxLoss = 'unrealized_fx_loss';

    public function label(): string
    {
        return match ($this) {
            self::ProductSalesRevenue => 'إيراد مبيعات المنتجات',
            self::ShippingRevenue => 'إيراد الشحن',
            self::SalesReturnsAndAllowances => 'مردودات ومسموحات المبيعات',
            self::CostOfGoodsSold => 'تكلفة البضاعة المباعة',
            self::OperatingExpenses => 'المصروفات التشغيلية',
            self::PurchaseRelatedExpenses => 'مصاريف الشراء المؤهلة للرسملة',
            self::PaymentProcessingExpenses => 'رسوم معالجة الدفع',
            self::InventoryLossesAndAdjustments => 'خسائر وتسويات المخزون',
            self::UnrealizedFxGain => 'أرباح إعادة تقييم العملة غير المحققة',
            self::UnrealizedFxLoss => 'خسائر إعادة تقييم العملة غير المحققة',
        };
    }

    public function accountType(): AccountType
    {
        return match ($this) {
            self::ProductSalesRevenue, self::ShippingRevenue, self::SalesReturnsAndAllowances, self::UnrealizedFxGain => AccountType::Revenue,
            self::CostOfGoodsSold, self::OperatingExpenses, self::PurchaseRelatedExpenses,
            self::PaymentProcessingExpenses, self::InventoryLossesAndAdjustments, self::UnrealizedFxLoss => AccountType::Expense,
        };
    }

    public function normalBalance(): NormalBalance
    {
        return match ($this) {
            self::SalesReturnsAndAllowances => NormalBalance::Debit,
            self::ProductSalesRevenue, self::ShippingRevenue, self::UnrealizedFxGain => NormalBalance::Credit,
            self::CostOfGoodsSold, self::OperatingExpenses, self::PurchaseRelatedExpenses,
            self::PaymentProcessingExpenses, self::InventoryLossesAndAdjustments, self::UnrealizedFxLoss => NormalBalance::Debit,
        };
    }

    public function isRequired(): bool
    {
        return in_array($this, [
            self::ProductSalesRevenue,
            self::SalesReturnsAndAllowances,
            self::CostOfGoodsSold,
            self::OperatingExpenses,
            self::InventoryLossesAndAdjustments,
        ], true);
    }
}
