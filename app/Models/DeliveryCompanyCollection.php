<?php

namespace App\Models;

use App\Enums\SypDenomination;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['delivery_company_id', 'order_id', 'sales_invoice_id', 'customer_open_item_id', 'company_open_item_id', 'payment_id', 'journal_entry_id', 'currency_code', 'syp_denomination', 'original_amount', 'normalized_amount', 'functional_amount', 'idempotency_key', 'confirmed_by'])]
class DeliveryCompanyCollection extends Model
{
    protected function casts(): array
    {
        return ['syp_denomination' => SypDenomination::class, 'original_amount' => 'decimal:4', 'normalized_amount' => 'decimal:4', 'functional_amount' => 'decimal:4'];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(DeliveryCompany::class, 'delivery_company_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function companyOpenItem(): BelongsTo
    {
        return $this->belongsTo(OpenItem::class, 'company_open_item_id');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(DeliveryCompanySettlementAllocation::class);
    }
}
