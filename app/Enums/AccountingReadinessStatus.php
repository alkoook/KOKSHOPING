<?php

namespace App\Enums;

enum AccountingReadinessStatus: string
{
    case Ready = 'ready';
    case NotReady = 'not_ready';
    case BusinessDecisionRequired = 'business_decision_required';
}
