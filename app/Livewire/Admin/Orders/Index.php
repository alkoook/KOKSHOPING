<?php

namespace App\Livewire\Admin\Orders;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Jobs\GenerateReportExport;
use App\Models\BackgroundTask;
use App\Models\Order;
use App\Models\ShippingArea;
use App\Models\ShippingMethod;
use App\Services\AuditService;
use App\Services\OrderService;
use App\Services\OrderShippingCompanyExportService;
use App\Services\OrderShippingManifestService;
use App\Services\UserFacingMessage;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Livewire\Component;
use Livewire\WithPagination;

class Index extends Component
{
    use WithPagination;

    public string $search = '';

    public string $status = '';

    public string $paymentStatus = '';

    public string $orderSource = '';

    public string $from = '';

    public string $to = '';

    public string $areaId = '';

    public string $shippingMethodId = '';

    /** @var list<int> */
    public array $selectedIds = [];

    public string $bulkStatus = '';

    public string $bulkShippingMethodId = '';

    public string $shippingPackageType = 'S Box';

    public string $bulkResult = '';

    /** @var list<string> */
    public array $bulkFailures = [];

    /** @var list<array{id:int, order_number:string, status_value:string, status_label:string}> */
    public array $printIneligible = [];

    public function selectPage(): void
    {
        abort_unless(auth()->user()->can('orders.view'), 403);
        $ids = app(OrderShippingManifestService::class)->query($this->activeFilters())
            ->latest('id')->forPage($this->getPage(), 20)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $this->selectedIds = array_values(array_unique([...$this->selectedIds, ...$ids]));
    }

    public function selectAllFiltered(): void
    {
        abort_unless(auth()->user()->can('orders.view'), 403);
        $ids = app(OrderShippingManifestService::class)->query($this->activeFilters())
            ->limit(501)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        if (count($ids) > 500) {
            $this->addError('selectedIds', 'يمكن تحديد 500 طلب كحد أقصى دفعة واحدة. ضيّق المرشحات ثم أعد المحاولة.');

            return;
        }

        $this->selectedIds = $ids;
        $this->resetErrorBag('selectedIds');
    }

    public function clearSelection(): void
    {
        $this->selectedIds = [];
        $this->printIneligible = [];
        $this->bulkResult = '';
        $this->bulkFailures = [];
    }

    public function printSelectedLabels(): void
    {
        abort_unless(auth()->user()->can('orders.view'), 403);
        $this->validate([
            'selectedIds' => ['required', 'array', 'min:1', 'max:500'],
            'selectedIds.*' => ['required', 'integer', 'distinct'],
        ]);

        $ids = array_values(array_unique(array_map('intval', $this->selectedIds)));
        $printable = OrderStatus::printable();
        $orders = Order::query()->whereKey($ids)->get(['id', 'order_number', 'status'])->keyBy('id');

        $ineligible = [];
        foreach ($ids as $id) {
            $order = $orders->get($id);
            if ($order === null || ! in_array($order->status, $printable, true)) {
                $ineligible[] = [
                    'id' => $id,
                    'order_number' => $order?->order_number ?? (string) $id,
                    'status_value' => $order?->status->value ?? 'missing',
                    'status_label' => $order?->status->label() ?? 'غير موجود',
                ];
            }
        }

        if ($ineligible !== []) {
            $this->printIneligible = $ineligible;
            $this->dispatch('kok-toast', type: 'warning', message: 'لا يمكن طباعة إيصالات بعض الطلبات المحددة؛ راجع التنبيه أدناه وألغِ تحديدها ثم أعد المحاولة.');

            return;
        }

        $this->printIneligible = [];
        $this->dispatch('kok-open-print-tab', url: route('admin.orders.labels', ['selected_ids' => $ids, 'paper' => '80']));
    }

    public function deselectIneligible(): void
    {
        if ($this->printIneligible === []) {
            return;
        }

        $ineligibleIds = array_column($this->printIneligible, 'id');
        $this->selectedIds = array_values(array_diff(array_map('intval', $this->selectedIds), $ineligibleIds));
        $this->printIneligible = [];
    }

    private function selectedOrders(): array
    {
        $this->validate(['selectedIds' => ['required', 'array', 'min:1', 'max:500'], 'selectedIds.*' => ['required', 'integer', 'distinct']]);
        $ids = array_values(array_unique(array_map('intval', $this->selectedIds)));
        $allowed = app(OrderShippingManifestService::class)->query($this->activeFilters())->whereKey($ids)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        if (count($allowed) !== count($ids)) {
            throw new DomainException('تغيّر بعض الطلبات المحددة أو لم تعد تطابق المرشحات. حدّث القائمة وأعد التحديد.');
        }

        return $ids;
    }

    public function changeSelectedStatus(OrderService $orders): void
    {
        abort_unless(auth()->user()->can('orders.update'), 403);
        $this->validate(['bulkStatus' => ['required', 'in:confirmed,processing,shipped,delivered,failed_delivery,cancelled']]);
        $next = OrderStatus::from($this->bulkStatus);
        abort_if($next === OrderStatus::Delivered && ! auth()->user()->can('sales.create'), 403);
        $this->processSelected(function (int $id) use ($orders, $next): void {
            $orders->transition(Order::query()->findOrFail($id), $next, auth()->user());
        });
    }

    public function assignSelectedShippingMethod(AuditService $audit): void
    {
        abort_unless(auth()->user()->can('orders.update'), 403);
        $this->validate(['bulkShippingMethodId' => ['required', 'integer', 'exists:shipping_methods,id']]);
        $method = ShippingMethod::query()->where('is_active', true)->whereNotNull('delivery_company_id')->findOrFail((int) $this->bulkShippingMethodId);
        $this->processSelected(function (int $id) use ($method, $audit): void {
            DB::transaction(function () use ($id, $method, $audit): void {
                $order = Order::query()->lockForUpdate()->findOrFail($id);
                if (! in_array($order->status, [OrderStatus::Pending, OrderStatus::Confirmed, OrderStatus::Processing], true)
                    || $order->salesInvoice()->exists() || $order->deliveryAssignment()->exists()) {
                    throw new DomainException('لا يمكن تغيير شركة التوصيل بعد الإرسال أو الترحيل أو إنشاء دفعة توصيل.');
                }
                $area = $method->areas()->where('is_active', true)->where('name', $order->shipping_area)->first();
                if ($area === null) {
                    throw new DomainException('منطقة الطلب غير متاحة لدى شركة التوصيل المحددة.');
                }
                $previous = $order->shipping_method_name;
                $order->update(['shipping_method_id' => $method->id, 'shipping_area_id' => $area->id, 'shipping_method_name' => $method->name]);
                $audit->record('order.shipping_company_assigned', $order, auth()->user(), oldValues: ['shipping_method_name' => $previous], newValues: ['shipping_method_name' => $method->name], request: request());
            }, attempts: 3);
        });
    }

    private function processSelected(callable $action): void
    {
        $this->resetErrorBag('selectedIds');
        $this->bulkResult = '';
        $this->bulkFailures = [];
        try {
            $ids = $this->selectedOrders();
        } catch (DomainException $exception) {
            $this->addError('selectedIds', UserFacingMessage::fromException($exception));

            return;
        }
        $failed = [];
        $successful = 0;
        foreach ($ids as $id) {
            try {
                $action($id);
                $successful++;
            } catch (\Throwable $exception) {
                $number = Order::query()->whereKey($id)->value('order_number') ?? (string) $id;
                $failed[] = $number.': '.($exception instanceof DomainException ? UserFacingMessage::fromException($exception) : 'تعذّر تنفيذ العملية. راجع الطلب.');
                if (! ($exception instanceof DomainException)) {
                    report($exception);
                }
            }
        }
        $this->selectedIds = [];
        $this->bulkResult = 'تم تنفيذ الإجراء لـ '.$successful.' من أصل '.count($ids).' طلب.';
        $this->bulkFailures = $failed;
        if ($failed !== []) {
            $this->addError('selectedIds', $this->bulkResult);
            $this->dispatch('kok-toast', type: 'warning', message: ($successful > 0 ? 'اكتملت بعض العمليات، ' : '').'تعذّر تنفيذ '.count($failed).' طلب.');
        } else {
            $this->dispatch('kok-toast', type: 'success', message: 'تم تحديث '.count($ids).' طلب بنجاح.');
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'status', 'paymentStatus', 'orderSource', 'from', 'to', 'areaId', 'shippingMethodId'], true)) {
            $this->selectedIds = [];
            $this->resetPage();
        }

        if ($property === 'selectedIds') {
            $this->printIneligible = [];
        }
    }

    /** @return array<string, string> */
    public function activeFilters(): array
    {
        return [
            'search' => trim($this->search), 'status' => $this->status,
            'payment_status' => $this->paymentStatus, 'order_source' => $this->orderSource, 'from' => $this->from, 'to' => $this->to,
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
            'orderSource' => ['nullable', 'in:storefront,facebook,instagram,whatsapp,phone,direct,other'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'areaId' => ['nullable', 'integer', 'exists:shipping_areas,id'],
            'shippingMethodId' => ['nullable', 'integer', 'exists:shipping_methods,id'],
            'selectedIds' => ['array', 'max:500'],
            'selectedIds.*' => ['integer', 'distinct'],
            'shippingPackageType' => $format === 'xlsx'
                ? ['required', 'in:'.implode(',', OrderShippingCompanyExportService::PACKAGE_TYPES)]
                : ['nullable', 'string'],
        ]);
        if ($scope === 'selected' && $this->selectedIds === []) {
            $this->addError('selectedIds', 'حدّد طلباً واحداً على الأقل.');

            return;
        }

        $filters = $this->activeFilters();
        $selectedIds = $scope === 'selected' ? array_values(array_map('intval', $this->selectedIds)) : [];
        if ($format === 'xlsx') {
            $query = app(OrderShippingManifestService::class)->query($filters, $selectedIds);
            $total = (clone $query)->count();
            $eligible = (clone $query)->whereIn('status', array_map(fn (OrderStatus $status): string => $status->value, OrderStatus::printable()))->count();
            if ($total === 0 || $eligible !== $total || ($scope === 'selected' && $total !== count($selectedIds))) {
                $this->addError('selectedIds', 'يتطلب ملف شركة التوصيل طلبات مؤكدة أو في مرحلة لاحقة، مع تحديد صحيح للطلبات والمرشحات.');

                return;
            }
        }
        $parameters = [
            'from' => $filters['from'] ?: 'كل التواريخ', 'to' => $filters['to'] ?: 'كل التواريخ',
            'currency' => 'متعدد العملات', 'filters' => $filters,
            'selected_ids' => $selectedIds,
            'package_type' => $this->shippingPackageType,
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

    public function exportForShippingCompany(string $scope = 'all'): void
    {
        abort_unless(auth()->user()->can('orders.view'), 403);
        abort_unless(in_array($scope, ['all', 'selected'], true), 422);
        $this->validate([
            'shippingPackageType' => ['required', 'in:'.implode(',', OrderShippingCompanyExportService::PACKAGE_TYPES)],
            'selectedIds' => ['array', 'max:500'],
            'selectedIds.*' => ['integer', 'distinct'],
        ]);

        $filters = $this->activeFilters();
        $selectedIds = $scope === 'selected' ? array_values(array_map('intval', $this->selectedIds)) : [];
        if ($scope === 'selected' && $selectedIds === []) {
            $this->addError('selectedIds', 'حدّد طلباً واحداً على الأقل.');

            return;
        }

        $query = app(OrderShippingManifestService::class)->query($filters, $selectedIds);
        $total = (clone $query)->count();
        $eligible = (clone $query)->whereIn('status', array_map(fn (OrderStatus $status): string => $status->value, OrderStatus::printable()))->count();
        if ($total === 0 || $eligible !== $total || ($scope === 'selected' && $total !== count($selectedIds))) {
            $this->addError('selectedIds', 'تصدير شركة التوصيل متاح للطلبات المؤكدة ومراحلها اللاحقة فقط. راجع التحديد والمرشحات.');

            return;
        }

        $parameters = [
            'filters' => $filters,
            'selected_ids' => $selectedIds,
            'package_type' => $this->shippingPackageType,
        ];
        $hash = hash('sha256', BackgroundTask::EXPORT_LAYOUT_VERSION.'|'.auth()->id().'|shipping_company_import|'.json_encode($parameters).'|'.now()->format('YmdHi'));
        $task = BackgroundTask::query()->firstOrCreate(['request_hash' => $hash], [
            'user_id' => auth()->id(), 'kind' => 'shipping_company_import', 'format' => 'xlsx',
            'status' => 'pending', 'parameters' => $parameters,
        ]);
        if ($task->wasRecentlyCreated) {
            GenerateReportExport::dispatch($task->id);
        }
        $this->resetErrorBag('selectedIds');
        $this->dispatch('kok-toast', type: 'info', message: 'أُضيف ملف شركة التوصيل إلى المهام الخلفية.');
    }

    public function render(OrderShippingManifestService $manifests): View
    {
        $selectedTotals = [];
        foreach (Order::query()->whereKey(array_slice($this->selectedIds, 0, 500))->get(['currency', 'grand_total']) as $selectedOrder) {
            $selectedTotals[$selectedOrder->currency] = bcadd($selectedTotals[$selectedOrder->currency] ?? '0.0000', (string) $selectedOrder->grand_total, 4);
        }
        $orders = $manifests->query($this->activeFilters())->with('customer:id,name')->withCount('items')
            ->latest('id')->paginate(20);

        return view('livewire.admin.orders.index', [
            'selectedTotals' => $selectedTotals,
            'orders' => $orders, 'statuses' => OrderStatus::cases(), 'paymentStatuses' => PaymentStatus::cases(),
            'areas' => ShippingArea::query()->orderBy('name')->get(['id', 'name']),
            'shippingMethods' => ShippingMethod::query()->orderBy('name')->get(['id', 'name']),
            'companyMethods' => ShippingMethod::query()->where('is_active', true)->whereNotNull('delivery_company_id')->orderBy('name')->get(['id', 'name']),
            'packageTypes' => OrderShippingCompanyExportService::PACKAGE_TYPES,
        ])->layout('layouts.app', ['title' => 'الطلبات']);
    }
}
