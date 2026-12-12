<?php

namespace App\Enums;

enum TreasuryAccountType: string
{
    case Cashbox = 'cashbox';
    case Bank = 'bank';
    case Wallet = 'wallet';
    case Courier = 'courier';

    public function label(): string
    {
        return match ($this) {
            self::Cashbox => 'صندوق نقدي',
            self::Bank => 'حساب بنكي',
            self::Wallet => 'محفظة إلكترونية',
            self::Courier => 'عهدة مندوب',
        };
    }
}
