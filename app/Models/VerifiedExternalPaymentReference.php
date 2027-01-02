<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VerifiedExternalPaymentReference extends Model
{
    public $timestamps = false;

    protected static function booted(): void
    {
        static::updating(fn () => throw new \DomainException('لا يمكن تعديل مرجع تحويل معتمد.'));
        static::deleting(fn () => throw new \DomainException('لا يمكن حذف مرجع تحويل معتمد.'));
    }
}
