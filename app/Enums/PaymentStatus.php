<?php

namespace App\Enums;

enum PaymentStatus: string
{
    case Unpaid = 'unpaid';
    case PendingVerification = 'pending_verification';
    case PartiallyPaid = 'partially_paid';
    case Paid = 'paid';
    case PartiallyRefunded = 'partially_refunded';
    case Refunded = 'refunded';
    case Failed = 'failed';
    case Completed = 'completed';
    case Reversed = 'reversed';

    public function label(): string
    {
        return match ($this) {
            self::Unpaid => 'غير مدفوع',
            self::PendingVerification => 'بانتظار التحقق',
            self::PartiallyPaid => 'مدفوع جزئيًا',
            self::Paid, self::Completed => 'مدفوع',
            self::Reversed => 'معكوس',
            self::PartiallyRefunded => 'مسترد جزئيًا',
            self::Refunded => 'مسترد',
            self::Failed => 'فشل الدفع',
        };
    }
}
