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
        return trans('enums.'.class_basename(self::class).'.'.$this->value, [], 'ar');
    }
}
