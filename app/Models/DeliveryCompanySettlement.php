<?php

namespace App\Models;

use App\Enums\SypDenomination;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['delivery_company_id', 'treasury_account_id', 'treasury_movement_id', 'fx_journal_entry_id', 'fee_expense_id', 'currency_code', 'syp_denomination', 'original_amount', 'normalized_amount', 'functional_amount', 'historical_functional_amount', 'fee_original_amount', 'fee_normalized_amount', 'fee_functional_amount', 'reference', 'idempotency_key', 'confirmed_by'])]
class DeliveryCompanySettlement extends Model
{
    protected function casts(): array
    {
        return ['syp_denomination' => SypDenomination::class, 'original_amount' => 'decimal:4', 'normalized_amount' => 'decimal:4', 'functional_amount' => 'decimal:4', 'historical_functional_amount' => 'decimal:4', 'fee_original_amount' => 'decimal:4', 'fee_normalized_amount' => 'decimal:4', 'fee_functional_amount' => 'decimal:4'];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(DeliveryCompany::class, 'delivery_company_id');
    }

    public function treasuryMovement(): BelongsTo
    {
        return $this->belongsTo(TreasuryMovement::class);
    }

    public function feeExpense(): BelongsTo
    {
        return $this->belongsTo(Expense::class, 'fee_expense_id');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(DeliveryCompanySettlementAllocation::class);
    }
}
