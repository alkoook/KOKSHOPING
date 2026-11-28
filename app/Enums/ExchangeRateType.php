<?php

namespace App\Enums;

enum ExchangeRateType: string
{
    case Accounting = 'accounting';
    case Commercial = 'commercial';
    case Derived = 'derived';
}
