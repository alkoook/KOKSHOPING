<?php

namespace App\Livewire\Admin\Reports;

use App\Jobs\GenerateReportExport;
use App\Models\AccountingConfiguration;
use App\Models\BackgroundTask;
use App\Models\Courier;
use App\Models\Currency;
use App\Models\ExpenseCategory;
use App\Models\ShippingArea;
use App\Models\ShippingMethod;
use App\Models\Warehouse;
use App\Services\ReportCenterService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Validator;
use Livewire\Component;
use Livewire\WithPagination;

class Center extends Component
{
    use WithPagination;

    public ?string $slug = null;

    public string $from = '';

    public string $to = '';

    public string $currency = 'USD';

    public string $search = '';

    public string $warehouseId = '';

    public string $areaId = '';

    public string $shippingMethodId = '';

    public string $paymentMethod = '';

    public string $courierId = '';

    public string $categoryId = '';

    public string $navigationSearch = '';

    public function mount(?string $slug = null): void
    {
        $this->slug = $slug;
        $this->from = now()->startOfMonth()->toDateString();
        $this->to = now()->toDateString();
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['from', 'to', 'currency', 'search', 'warehouseId', 'areaId', 'shippingMethodId', 'paymentMethod', 'courierId', 'categoryId'], true)) {
            $this->resetPage();
        }
    }

    public function preset(string $period): void
    {
        $today = CarbonImmutable::today(config('app.business_timezone'));
        [$from, $to] = match ($period) {
            'today' => [$today, $today],
            'yesterday' => [$today->subDay(), $today->subDay()],
            'week' => [$today->startOfWeek(), $today],
            'month' => [$today->startOfMonth(), $today],
            'quarter' => [$today->startOfQuarter(), $today],
            'year' => [$today->startOfYear(), $today],
            default => abort(422),
        };
        $this->from = $from->toDateString();
        $this->to = $to->toDateString();
        $this->resetPage();
    }

    public function requestExport(string $format): void
    {
        abort_unless(auth()->user()?->can('reports.view'), 403);
        abort_unless($this->slug !== null && isset(ReportCenterService::CATALOG[$this->slug]), 404);
        abort_unless(in_array($format, ['xlsx', 'pdf'], true), 422);
        if (in_array($this->slug, ['customers', 'receivables'], true)) {
            abort_unless(auth()->user()->can('customers.manage'), 403);
        }
        if (in_array($this->slug, ['suppliers', 'payables'], true)) {
            abort_unless(auth()->user()->can('suppliers.manage'), 403);
        }
        if (in_array($this->slug, ['profit-loss', 'receivables', 'payables', 'treasury', 'financial-position'], true)
            && AccountingConfiguration::query()->where('singleton_key', 1)->value('functional_currency_code') === null) {
            $this->addError('export', 'يجب اعتماد العملة الوظيفية قبل تصدير التقارير الدفترية.');

            return;
        }
        $validated = $this->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'currency' => ['required', 'string', 'size:3'],
            'search' => ['string', 'max:120'],
            'warehouseId' => ['nullable', 'integer', 'exists:warehouses,id'],
            'areaId' => ['nullable', 'integer', 'exists:shipping_areas,id'],
            'shippingMethodId' => ['nullable', 'integer', 'exists:shipping_methods,id'],
            'paymentMethod' => ['nullable', 'string', 'max:50'],
            'courierId' => ['nullable', 'integer', 'exists:couriers,id'],
            'categoryId' => ['nullable', 'integer', 'exists:expense_categories,id'],
        ]);
        $parameters = ['from' => $validated['from'], 'to' => $validated['to'], 'currency' => strtoupper($validated['currency']), 'search' => trim($validated['search']),
            'filters' => $this->activeFilters()];
        $kind = 'center:'.$this->slug;
        $hash = hash('sha256', BackgroundTask::EXPORT_LAYOUT_VERSION.'|'.auth()->id().'|'.$kind.'|'.$format.'|'.json_encode($parameters).'|'.now()->toDateString());
        $task = BackgroundTask::query()->firstOrCreate(['request_hash' => $hash], [
            'user_id' => auth()->id(), 'kind' => $kind, 'format' => $format,
            'status' => 'pending', 'parameters' => $parameters,
        ]);
        if ($task->wasRecentlyCreated) {
            GenerateReportExport::dispatch($task->id);
        }
        $this->dispatch('kok-toast', type: 'info', message: 'أُضيف التقرير إلى قائمة المهام الخلفية.');
    }

    public function render(ReportCenterService $reports): View
    {
        abort_unless(auth()->user()?->can('reports.view'), 403);
        $validFilters = Validator::make(['from' => $this->from, 'to' => $this->to, 'currency' => $this->currency, 'search' => $this->search], [
            'from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'currency' => ['required', 'string', 'size:3'],
            'search' => ['string', 'max:120'],
        ])->passes();
        if ($this->slug === 'customers' || $this->slug === 'receivables') {
            abort_unless(auth()->user()->can('customers.manage'), 403);
        }
        if ($this->slug === 'suppliers' || $this->slug === 'payables') {
            abort_unless(auth()->user()->can('suppliers.manage'), 403);
        }
        $result = $this->slug === null || ! $validFilters ? null : $reports->report($this->slug, $this->from, $this->to, $this->currency, trim($this->search), $this->activeFilters());

        return view('livewire.admin.reports.center', [
            'catalog' => ReportCenterService::CATALOG,
            'result' => $result,
            'filterError' => $validFilters ? null : 'تاريخ الفترة أو العملة أو نص البحث غير صالح.',
            'currencies' => Currency::query()->where('is_active', true)->orderBy('code')->get(['code', 'name']),
            'warehouses' => in_array($this->slug, ['inventory-valuation', 'inventory-movements', 'inventory-performance'], true) ? Warehouse::query()->orderBy('name')->get(['id', 'name']) : collect(),
            'areas' => $this->slug === 'orders' ? ShippingArea::query()->orderBy('name')->get(['id', 'name']) : collect(),
            'shippingMethods' => $this->slug === 'orders' ? ShippingMethod::query()->orderBy('name')->get(['id', 'name']) : collect(),
            'couriers' => $this->slug === 'couriers' ? Courier::query()->orderBy('name')->get(['id', 'name']) : collect(),
            'expenseCategories' => $this->slug === 'expenses' ? ExpenseCategory::query()->orderBy('name')->get(['id', 'name']) : collect(),
        ])->layout('layouts.app', ['title' => 'التقارير والتحليلات']);
    }

    /** @return array<string, string> */
    private function activeFilters(): array
    {
        return array_filter([
            'warehouse_id' => $this->warehouseId, 'area_id' => $this->areaId,
            'shipping_method_id' => $this->shippingMethodId, 'payment_method' => $this->paymentMethod,
            'courier_id' => $this->courierId, 'category_id' => $this->categoryId,
        ], fn (string $value): bool => $value !== '');
    }
}
