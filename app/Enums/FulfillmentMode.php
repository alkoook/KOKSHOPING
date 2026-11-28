<?php

namespace App\Enums;

enum FulfillmentMode: string
{
    case StockOwned = 'stock_owned';
    case SupplierSourced = 'supplier_sourced';
}
