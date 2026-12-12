<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Models\Customer;
use App\Models\PurchaseInvoice;
use App\Models\SalesInvoice;
use App\Models\Supplier;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class MerchantDebtService
{
    public function parties(bool $customers, string $search = '', string $currency = ''): Builder
    {
        $partyModel = $customers ? new Customer : new Supplier;
        $invoiceModel = $customers ? new SalesInvoice : new PurchaseInvoice;
        $partyTable = $partyModel->getTable();
        $invoiceTable = $invoiceModel->getTable();
        $partyForeignKey = $customers ? 'customer_id' : 'supplier_id';
        $type = $customers ? 'receivable' : 'payable';

        $invoiceTotals = DB::table($invoiceTable)
            ->where('status', DocumentStatus::Posted->value)
            ->selectRaw("{$partyForeignKey} AS party_id, currency, SUM(grand_total) AS invoiced, SUM(paid_total) AS paid")
            ->groupBy($partyForeignKey, 'currency');

        return DB::table('open_items AS items')
            ->join("{$partyTable} AS parties", 'parties.id', '=', 'items.party_id')
            ->leftJoinSub($invoiceTotals, 'invoices', fn ($join) => $join->on('invoices.party_id', '=', 'items.party_id')->on('invoices.currency', '=', 'items.currency_code'))
            ->where('items.party_type', $partyModel->getMorphClass())
            ->where('items.type', $type)
            ->whereNotIn('items.status', ['draft', 'cancelled'])
            ->when($search !== '', fn (Builder $query) => $query->where('parties.name', 'like', '%'.$search.'%'))
            ->when($currency !== '', fn (Builder $query) => $query->where('items.currency_code', $currency))
            ->groupBy('items.party_id', 'parties.name', 'items.currency_code')
            ->selectRaw('items.party_id, parties.name, items.currency_code, MAX(COALESCE(invoices.invoiced, 0)) AS invoiced, MAX(COALESCE(invoices.paid, 0)) AS paid, SUM(items.outstanding_amount) AS remaining, MIN(CASE WHEN items.outstanding_amount > 0 THEN items.due_date END) AS earliest_due')
            ->havingRaw('SUM(items.outstanding_amount) > 0')
            ->orderBy('parties.name');
    }

    public function openInvoices(bool $customers, string $search = '', string $currency = ''): Builder
    {
        $partyModel = $customers ? new Customer : new Supplier;
        $invoiceModel = $customers ? new SalesInvoice : new PurchaseInvoice;

        return DB::table('open_items AS items')
            ->join($partyModel->getTable().' AS parties', 'parties.id', '=', 'items.party_id')
            ->leftJoin($invoiceModel->getTable().' AS invoices', function ($join) use ($invoiceModel): void {
                $join->on('invoices.id', '=', 'items.source_id')->where('items.source_type', $invoiceModel->getMorphClass());
            })
            ->where('items.party_type', $partyModel->getMorphClass())
            ->where('items.type', $customers ? 'receivable' : 'payable')
            ->whereNotIn('items.status', ['draft', 'cancelled'])
            ->where('items.outstanding_amount', '>', 0)
            ->when($search !== '', fn (Builder $query) => $query->where('parties.name', 'like', '%'.$search.'%'))
            ->when($currency !== '', fn (Builder $query) => $query->where('items.currency_code', $currency))
            ->select('items.id', 'items.party_id', 'parties.name AS party_name', 'items.item_number', 'items.currency_code', 'items.normalized_amount', 'items.outstanding_amount', 'items.due_date', 'items.recognized_on', 'invoices.id AS invoice_id', 'invoices.invoice_number')
            ->orderBy('items.due_date')
            ->orderBy('items.id');
    }
}
