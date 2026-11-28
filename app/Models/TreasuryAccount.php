<?php

namespace App\Models;

use App\Enums\FundOwnership;
use App\Enums\TreasuryAccountType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'type', 'fund_ownership', 'currency_code', 'ledger_account_id', 'balance', 'functional_balance', 'is_active', 'created_by'])]
class TreasuryAccount extends Model
{
    protected function casts(): array
    {
        return [
            'type' => TreasuryAccountType::class,
            'fund_ownership' => FundOwnership::class,
            'balance' => 'decimal:4',
            'functional_balance' => 'decimal:4',
            'is_active' => 'boolean',
        ];
    }

    public function ledgerAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'ledger_account_id');
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency_code', 'code');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(TreasuryMovement::class);
    }
}
