<?php

namespace App\Enums;

enum SettlementDirection: string
{
    case Receipt = 'receipt';
    case Disbursement = 'disbursement';
}
