<?php

namespace App\Livewire\Admin\Orders;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Jobs\GenerateReportExport;
use App\Models\BackgroundTask;
use App\Models\ShippingArea;
use App\Models\ShippingMethod;
use App\Services\OrderShippingManifestService;
use Illuminate\Contracts\View\View;
use Livewire\Component;
use Livewire\WithPagination;

class Index extends Component
{
    use WithPagination;

    public string $search = '';

    public string $status = '';

    public string $paymentStatus = '';

    public string $from = '';

    public string $to = '';

    public string $areaId = '';

    public string $shippingMethodId = '';

    /** @var list<int> */
    public array $selectedIds = [];

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'status', 'paymentStatus', 'from', 'to', 'areaId', 'shippingMethodId'], true)) {
            $this->selectedIds = [];
            $this->resetPage();
        }
    }

    /** @return array<string, string> */
    public function activeFilters(): array
    {
        return [
            'search' => trim($this->search), 'status' => $this->status,
            'payment_status' => $this->paymentStatus, 'from' => $this->from, 'to' => $this->to,
            'area_id' => $this->areaId, 'shipping_method_id' => $this->shippingMethodId,
        ];
    }

    public function requestExport(string $format, string $scope = 'all'): void
    {
        abort_unless(auth()->user()->can('orders.view'), 403);
        abort_unless(in_array($format, ['pdf', 'xlsx'], true) && in_array($scope, ['all', 'selected'], true), 422);
        $this->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'in:'.implode(',', array_column(OrderStatus::cases(), 'value'))],
            'paymentStatus' => ['nullable', 'in:'.implode(',', array_column(PaymentStatus::cases(), 'value'))],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'areaId' => ['nullable', 'integer', 'exists:shipping_areas,id'],
            'shippingMethodId' => ['nullable', 'integer', 'exists:shipping_methods,id'],
            'selectedIds' => ['array', 'max:500'],
            'selectedIds.*' => ['integer', 'distinct'],
        ]);
        if ($scope === 'selected' && $this->selectedIds === []) {
            $this->addError('selectedIds', 'حدّد طلباً واحداً على الأقل.');

            return;
        }

        $filters = $this->activeFilters();
        $parameters = [
            'from' => $filters['from'] ?: 'كل التواريخ', 'to' => $filters['to'] ?: 'كل التواريخ',
            'currency' => 'متعدد العملات', 'filters' => $filters,
            'selected_ids' => $scope === 'selected' ? array_values(array_map('intval', $this->selectedIds)) : [],
        ];
        $hash = hash('sha256', BackgroundTask::EXPORT_LAYOUT_VERSION.'|'.auth()->id().'|orders_manifest|'.$format.'|'.json_encode($parameters).'|'.now()->format('YmdHi'));
        $task = BackgroundTask::query()->firstOrCreate(['request_hash' => $hash], [
            'user_id' => auth()->id(), 'kind' => 'orders_manifest', 'format' => $format,
            'status' => 'pending', 'parameters' => $parameters,
        ]);
        if ($task->wasRecentlyCreated) {
            GenerateReportExport::dispatch($task->id);
        }
        $this->dispatch('kok-toast', type: 'info', message: 'أُضيف كشف الطلبات إلى المهام الخلفية.');
    }

    public function render(OrderShippingManifestService $manifests): View
    {
        $orders = $manifests->query($this->activeFilters())->with('customer:id,name')->withCount('items')
            ->latest('id')->paginate(20);

        return view('livewire.admin.orders.index', [
            'orders' => $orders, 'statuses' => OrderStatus::cases(), 'paymentStatuses' => PaymentStatus::cases(),
            'areas' => ShippingArea::query()->orderBy('name')->get(['id', 'name']),
            'shippingMethods' => ShippingMethod::query()->orderBy('name')->get(['id', 'name']),
        ])->layout('layouts.app', ['title' => 'الطلبات']);
    }
}
