<?php

namespace App\Livewire\Admin\Suppliers;

use App\Jobs\GenerateReportExport;
use App\Models\BackgroundTask;
use App\Services\MerchantDebtService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Livewire\Component;
use Livewire\WithPagination;

class Debts extends Component
{
    use WithPagination;

    public string $search = '';

    public string $currency = '';

    public function requestExport(string $format): void
    {
        abort_unless(auth()->user()->can('suppliers.manage') && in_array($format, ['pdf', 'xlsx'], true), 403);
        $validated = $this->validate(['search' => ['nullable', 'string', 'max:120'], 'currency' => ['nullable', 'in:USD,SYP']]);
        $parameters = ['from' => 'الحالي', 'to' => 'الحالي', 'currency' => 'حسب الطرف', 'search' => trim($validated['search']), 'filters' => ['currency' => $validated['currency']]];
        $hash = hash('sha256', BackgroundTask::EXPORT_LAYOUT_VERSION.'|'.auth()->id().'|merchant_supplier_debts|'.$format.'|'.json_encode($parameters).'|'.now()->format('YmdHi'));
        $task = BackgroundTask::query()->firstOrCreate(['request_hash' => $hash], [
            'user_id' => auth()->id(), 'kind' => 'merchant_supplier_debts', 'format' => $format,
            'status' => 'pending', 'parameters' => $parameters,
        ]);
        if ($task->wasRecentlyCreated) {
            GenerateReportExport::dispatch($task->id);
        }
        $this->dispatch('kok-toast', type: 'info', message: 'أُضيف كشف ذمم الموردين إلى ملفات التصدير.');
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'currency'], true)) {
            $this->resetPage();
            $this->resetPage('invoicesPage');
        }
    }

    public function render(MerchantDebtService $debts): View
    {
        abort_unless(auth()->user()->can('suppliers.manage'), 403);
        $parties = $debts->parties(false, $this->search, $this->currency)->paginate(20);
        $totals = DB::query()->fromSub($debts->parties(false, $this->search), 'debts')
            ->selectRaw('currency_code, SUM(remaining) AS remaining')->groupBy('currency_code')->get();
        $invoices = $debts->openInvoices(false, $this->search, $this->currency)->paginate(15, pageName: 'invoicesPage');

        return view('livewire.admin.suppliers.debts', compact('parties', 'totals', 'invoices'))
            ->layout('layouts.app', ['title' => 'عليي للموردين']);
    }
}
