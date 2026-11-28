<?php

namespace App\Enums;

enum MerchantPlanStatus: string
{
    case Active = 'active';
    case Inactive = 'inactive';
    case Archived = 'archived';
}
