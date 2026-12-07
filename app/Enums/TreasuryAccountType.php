<?php

namespace App\Enums;

enum TreasuryAccountType: string
{
    case Cashbox = 'cashbox';
    case Bank = 'bank';
    case Wallet = 'wallet';
    case Courier = 'courier';
}
