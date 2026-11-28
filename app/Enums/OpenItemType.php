<?php

namespace App\Enums;

enum OpenItemType: string
{
    case Receivable = 'receivable';
    case Payable = 'payable';
}
