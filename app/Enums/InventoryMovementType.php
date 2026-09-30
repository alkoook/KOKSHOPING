<?php

namespace App\Enums;

enum InventoryMovementType: string
{
    case Purchase = 'purchase';
    case Sale = 'sale';
    case SaleReturn = 'sale_return';
    case PurchaseReturn = 'purchase_return';
    case Adjustment = 'adjustment';
    case Damage = 'damage';
    case Loss = 'loss';
    case TransferIn = 'transfer_in';
    case TransferOut = 'transfer_out';
}
