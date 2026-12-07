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
        return match ($this) {
            self::Physical => 'منتج مادي',
            self::Digital => 'منتج رقمي',
            self::Service => 'خدمة',
            self::RealEstate => 'عقار',
            self::Vehicle => 'مركبة',
        };
    }

    public function tracksInventoryByDefault(): bool
    {
        return $this === self::Physical || $this === self::Vehicle;
    }
}
