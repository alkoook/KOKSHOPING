<?php

namespace App\Enums;

enum PaymentMethod: string
{
    case Cash = 'cash';
    case Card = 'card';
    case BankTransfer = 'bank_transfer';
    case Wallet = 'wallet';
    case ShamCash = 'sham_cash';
    case Credit = 'credit';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Cash => 'نقداً',
            self::Card => 'بطاقة',
            self::BankTransfer => 'تحويل مصرفي',
            self::Wallet => 'محفظة إلكترونية',
            self::ShamCash => 'Sham Cash',
            self::Credit => 'آجل',
            self::Other => 'أخرى',
        };
    }
}
