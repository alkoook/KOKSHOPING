<?php

namespace App\Enums;

enum OrderStatus: string
{
    case Pending = 'pending';
    case Confirmed = 'confirmed';
    case Processing = 'processing';
    case Shipped = 'shipped';
    case Delivered = 'delivered';
    case FailedDelivery = 'failed_delivery';
    case Cancelled = 'cancelled';
    case Returned = 'returned';
    case Refunded = 'refunded';

    /** @return list<self> */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Pending => [self::Confirmed, self::Cancelled],
            self::Confirmed => [self::Processing, self::Cancelled],
            self::Processing => [self::Shipped, self::Cancelled],
            self::Shipped => [self::Delivered, self::FailedDelivery],
            self::FailedDelivery => [self::Shipped],
            self::Delivered => [],
            self::Returned => [],
            self::Cancelled, self::Refunded => [],
        };
    }

    public function canTransitionTo(self $status): bool
    {
        return in_array($status, $this->allowedTransitions(), true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'قيد المراجعة',
            self::Confirmed => 'مؤكد',
            self::Processing => 'قيد التجهيز',
            self::Shipped => 'خرج للتوصيل',
            self::Delivered => 'تم التسليم',
            self::FailedDelivery => 'فشل التسليم — بانتظار استلام الشحنة وفحصها',
            self::Cancelled => 'ملغي',
            self::Returned => 'مرتجع',
            self::Refunded => 'مسترد',
        };
    }
}
