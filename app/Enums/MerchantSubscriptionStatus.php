<?php

namespace App\Enums;

enum MerchantSubscriptionStatus: string
{
    case Scheduled = 'scheduled';
    case Active = 'active';
    case Suspended = 'suspended';
    case Expired = 'expired';
    case Cancelled = 'cancelled';
}
