<?php

namespace App\Enums;

enum PartyStatus: string
{
    case Active = 'active';
    case Inactive = 'inactive';
    case Blocked = 'blocked';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'نشط',
            self::Inactive => 'متوقف',
            self::Blocked => 'محظور',
        };
    }
}
