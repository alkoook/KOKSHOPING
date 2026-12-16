<?php

namespace App\Enums;

enum ControlAccountPurpose: string
{
    case Receivables = 'receivables';
    case DeliveryCompanyReceivables = 'delivery_company_receivables';
    case Payables = 'payables';
    case CustomerAdvances = 'customer_advances';
    case SupplierAdvances = 'supplier_advances';
    case RealizedFxGain = 'realized_fx_gain';
    case RealizedFxLoss = 'realized_fx_loss';
    case ThirdPartyFunds = 'third_party_funds';
    case InventoryAsset = 'inventory_asset';
    case QuarantinedInventory = 'quarantined_inventory';
    case GoodsReceivedNotInvoiced = 'goods_received_not_invoiced';
    case CustomerRefundsPayable = 'customer_refunds_payable';
    case SalesTaxPayable = 'sales_tax_payable';
    case RecoverablePurchaseTax = 'recoverable_purchase_tax';

    public function label(): string
    {
        return trans('enums.'.class_basename(self::class).'.'.$this->value, [], 'ar');
    }

    public function accountType(): AccountType
    {
        return match ($this) {
            self::Receivables, self::DeliveryCompanyReceivables, self::SupplierAdvances, self::InventoryAsset, self::QuarantinedInventory, self::RecoverablePurchaseTax => AccountType::Asset,
            self::Payables, self::CustomerAdvances, self::ThirdPartyFunds,
            self::GoodsReceivedNotInvoiced, self::CustomerRefundsPayable, self::SalesTaxPayable => AccountType::Liability,
            self::RealizedFxGain => AccountType::Revenue,
            self::RealizedFxLoss => AccountType::Expense,
        };
    }

    public function normalBalance(): NormalBalance
    {
        return match ($this) {
            self::Receivables, self::DeliveryCompanyReceivables, self::SupplierAdvances, self::InventoryAsset, self::QuarantinedInventory, self::RecoverablePurchaseTax,
            self::RealizedFxLoss => NormalBalance::Debit,
            self::Payables, self::CustomerAdvances, self::ThirdPartyFunds, self::GoodsReceivedNotInvoiced,
            self::CustomerRefundsPayable, self::SalesTaxPayable, self::RealizedFxGain => NormalBalance::Credit,
        };
    }

    public function isRequired(): bool
    {
        return ! $this->isOptionalUntilApproval() && ! in_array($this, [self::GoodsReceivedNotInvoiced, self::QuarantinedInventory], true);
    }

    public function isOptionalUntilApproval(): bool
    {
        return in_array($this, [self::SalesTaxPayable, self::RecoverablePurchaseTax], true);
    }
}
