<?php

namespace App\Enums;

enum PaymentAttemptStatus: string
{
    case PendingVerification = 'pending_verification';
    case Verified = 'verified';
    case Rejected = 'rejected';
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::PendingVerification => 'بانتظار التحقق',
            self::Verified => 'تم التحقق',
            self::Rejected => 'مرفوض',
            self::Failed => 'فشل',
        };
    }
}
