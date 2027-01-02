<?php

namespace App\Enums;

enum SypDenomination: string
{
    case Old = 'old';
    case New = 'new';

    public static function forCurrentOperation(string $currency, ?self $requested = null): ?self
    {
        if (! in_array(strtoupper($currency), ['SYP', 'USD'], true)) {
            throw new \DomainException('اختر الليرة السورية أو الدولار الأمريكي للعمليات الجديدة.');
        }
        if ($requested === self::Old) {
            throw new \DomainException('لا يمكن إنشاء عملية جديدة بوحدة الليرة التاريخية؛ استخدم الليرة السورية الحالية.');
        }
        if (strtoupper($currency) !== 'SYP') {
            if ($requested !== null) {
                throw new \DomainException('اختر عملة العملية فقط؛ بيانات الليرة لا تنطبق على هذه العملة.');
            }

            return null;
        }

        return self::New;
    }
}
