<?php

namespace App\Enums;

enum ProductStatus: string
{
    case Draft = 'draft';
    case Scheduled = 'scheduled';
    case Active = 'active';
    case Archived = 'archived';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'مسودة',
            self::Scheduled => 'مجدول',
            self::Active => 'نشط',
            self::Archived => 'مؤرشف',
        };
    }
}
