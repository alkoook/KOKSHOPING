<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CourierSettlement;
use Illuminate\Contracts\View\View;

class DeliverySettlementReceiptController extends Controller
{
    public function __invoke(CourierSettlement $settlement): View
    {
        abort_unless(auth()->user()?->can('delivery.settle'), 403);
        $settlement->load(['courier', 'batch', 'sourceTreasury', 'destinationTreasury', 'approver']);

        return view('livewire.admin.delivery.settlement-receipt', ['settlement' => $settlement]);
    }
}
