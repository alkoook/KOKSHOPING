<?php

namespace App\Enums;

enum PaymentMethod: string
{
    case Cash = 'cash';
    case Card = 'card';
    case BankTransfer = 'bank_transfer';
    case Wallet = 'wallet';
    case ShamCash = 'sham_cash';
    case CashOnDelivery = 'cash_on_delivery';
    case Credit = 'credit';
    case Other = 'other';

    public function label(): string
    {
        return trans('enums.'.class_basename(self::class).'.'.$this->value, [], 'ar');
    }
}
