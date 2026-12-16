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
        return trans('enums.'.class_basename(self::class).'.'.$this->value, [], 'ar');
    }
}
