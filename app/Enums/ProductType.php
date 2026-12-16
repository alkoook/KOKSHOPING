<?php

namespace App\Enums;

enum ProductType: string
{
    case Physical = 'physical';
    case Digital = 'digital';
    case Service = 'service';
    case RealEstate = 'real_estate';
    case Vehicle = 'vehicle';

    public function label(): string
    {
        return trans('enums.'.class_basename(self::class).'.'.$this->value, [], 'ar');
    }

    public function tracksInventoryByDefault(): bool
    {
        return $this === self::Physical || $this === self::Vehicle;
    }
}
