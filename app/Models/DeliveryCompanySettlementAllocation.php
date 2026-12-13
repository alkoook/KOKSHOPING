<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['delivery_company_settlement_id', 'delivery_company_collection_id', 'normalized_amount', 'functional_amount'])]
class DeliveryCompanySettlementAllocation extends Model
{
    protected function casts(): array
    {
        return ['normalized_amount' => 'decimal:4', 'functional_amount' => 'decimal:4'];
    }

    public function settlement(): BelongsTo
    {
        return $this->belongsTo(DeliveryCompanySettlement::class, 'delivery_company_settlement_id');
    }

    public function collection(): BelongsTo
    {
        return $this->belongsTo(DeliveryCompanyCollection::class, 'delivery_company_collection_id');
    }
}
