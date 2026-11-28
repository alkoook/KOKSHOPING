<?php

namespace App\Enums;

enum FinancialPeriodStatus: string
{
    case Open = 'open';
    case SoftClosed = 'soft_closed';
    case Closed = 'closed';
}
