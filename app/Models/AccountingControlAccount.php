<?php

namespace App\Models;

use App\Enums\ControlAccountPurpose;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['purpose', 'account_id', 'configured_by'])]
class AccountingControlAccount extends Model
{
    protected function casts(): array
    {
        return ['purpose' => ControlAccountPurpose::class];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function configuredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'configured_by');
    }
}
