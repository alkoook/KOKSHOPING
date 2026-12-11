<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\OpenItem;
use App\Models\SettlementPayment;
use App\Models\Supplier;

class PartyAccountSummaryService
{
    /** @return list<array{currency:string,recognized:string,outstanding:string,unapplied:string}> */
    public function summarize(Customer|Supplier $party): array
    {
        $items = OpenItem::query()
            ->where('party_type', $party->getMorphClass())
            ->where('party_id', $party->getKey())
            ->whereNotIn('status', ['draft', 'cancelled'])
            ->selectRaw('currency_code, SUM(normalized_amount) as recognized, SUM(outstanding_amount) as outstanding')
            ->groupBy('currency_code')
            ->get()
            ->keyBy('currency_code');

        $payments = SettlementPayment::query()
            ->where('party_type', $party->getMorphClass())
            ->where('party_id', $party->getKey())
            ->whereIn('status', ['posted', 'partially_applied'])
            ->selectRaw('currency_code, SUM(unapplied_amount) as unapplied')
            ->groupBy('currency_code')
            ->get()
            ->keyBy('currency_code');

        return $items->keys()->merge($payments->keys())->unique()->sort()->map(fn (string $currency): array => [
            'currency' => $currency,
            'recognized' => bcadd((string) ($items->get($currency)?->recognized ?? '0'), '0', 4),
            'outstanding' => bcadd((string) ($items->get($currency)?->outstanding ?? '0'), '0', 4),
            'unapplied' => bcadd((string) ($payments->get($currency)?->unapplied ?? '0'), '0', 4),
        ])->values()->all();
    }
}
