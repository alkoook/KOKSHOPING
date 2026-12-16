<?php

namespace App\Livewire\Admin\Delivery;

use App\Enums\OrderStatus;
use App\Models\Courier;
use App\Models\CourierFinancialAdjustment;
use App\Models\DeliveryAssignment;
use App\Models\DeliveryBatch;
use App\Models\Order;
use App\Models\ShippingArea;
use App\Models\ShippingMethod;
use App\Services\DeliveryOperationsService;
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

    public string $areaId = '';

    public string $methodId = '';

    public string $paymentMethod = '';

    public string $from = '';

    public string $to = '';

    public string $courierId = '';

    public string $notes = '';

    /** @var list<int> */
    public array $selected = [];

    public function prepareSelected(DeliveryOperationsService $operations): void
    {
        abort_unless(auth()->user()->can('delivery.dispatch'), 403);
        try {
            $count = $operations->prepare($this->selected, auth()->user());
            $this->selected = [];
            $this->dispatch('kok-toast', type: 'success', message: "تم تجهيز {$count} طلب.");
        } catch (DomainException $exception) {
            $this->addError('delivery', UserFacingMessage::fromException($exception));
        }
    }

    public function createBatch(DeliveryOperationsService $operations): void
    {
        abort_unless(auth()->user()->can('delivery.dispatch'), 403);
        $validated = $this->validate(['courierId' => ['required', 'integer', 'exists:couriers,id'], 'notes' => ['nullable', 'string', 'max:1000']]);
        try {
            $batch = $operations->createBatch(Courier::query()->findOrFail($validated['courierId']), $this->selected, auth()->user(), $validated['notes']);
            $this->redirectRoute('admin.delivery.batches.show', ['batch' => $batch->id], navigate: true);
        } catch (DomainException $exception) {
            $this->addError('delivery', UserFacingMessage::fromException($exception));
        }
    }

    public function render(): View
    {
        abort_unless(auth()->user()?->can('delivery.dispatch'), 403);

        $orders = Order::query()->with(['deliveryAssignment.courier', 'items'])->withCount('items')
            ->whereIn('status', [OrderStatus::Confirmed->value, OrderStatus::Processing->value, OrderStatus::Shipped->value, OrderStatus::FailedDelivery->value])
            ->when($this->search !== '', fn ($query) => $query->where(fn ($query) => $query->where('order_number', 'like', '%'.$this->search.'%')->orWhere('customer_name', 'like', '%'.$this->search.'%')))
            ->when($this->status !== '', fn ($query) => $query->where('status', $this->status))
            ->when($this->areaId !== '', fn ($query) => $query->where('shipping_area_id', $this->areaId))
            ->when($this->methodId !== '', fn ($query) => $query->where('shipping_method_id', $this->methodId))
            ->when($this->paymentMethod !== '', fn ($query) => $query->where('payment_method', $this->paymentMethod))
            ->when($this->from !== '', fn ($query) => $query->whereDate('created_at', '>=', $this->from))
            ->when($this->to !== '', fn ($query) => $query->whereDate('created_at', '<=', $this->to))
            ->latest('id')->paginate(30);

        $picking = $this->selected === [] ? collect() : DB::table('order_items as items')->join('orders', 'orders.id', '=', 'items.order_id')
            ->whereIn('items.order_id', array_slice(array_map('intval', $this->selected), 0, 100))
            ->whereIn('orders.status', [OrderStatus::Confirmed->value, OrderStatus::Processing->value])
            ->selectRaw('items.product_name, items.sku, SUM(items.quantity) quantity')
            ->groupBy('items.product_name', 'items.sku')->orderBy('items.product_name')->get();

        $awaitingProcurement = DB::table('supplier_quantity_reservations as reservations')
            ->join('order_items', 'order_items.id', '=', 'reservations.order_item_id')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('reservations.status', 'reserved')
            ->whereIn('orders.status', [OrderStatus::Confirmed->value, OrderStatus::Processing->value])
            ->distinct()->count('orders.id');
        $custody = DB::table('courier_treasury_accounts as links')
            ->join('treasury_accounts as accounts', 'accounts.id', '=', 'links.treasury_account_id')
            ->where('accounts.balance', '>', 0)
            ->selectRaw('accounts.currency_code, SUM(accounts.balance) balance')
            ->groupBy('accounts.currency_code')->pluck('balance', 'currency_code');

        $warnings = [
            ['label' => 'نتائج توصيل تنتظر الاعتماد', 'count' => DeliveryAssignment::query()->where('status', 'reported')->count()],
            ['label' => 'طرود فشل تسليمها وتنتظر الاستلام', 'count' => DeliveryAssignment::query()->where('status', 'failed')->count()],
            ['label' => 'طرود معزولة تنتظر قرار الفحص', 'count' => DeliveryAssignment::query()->where('status', 'quarantined')->count()],
            ['label' => 'تكليفات مرسلة متأخرة أكثر من يوم', 'count' => DeliveryAssignment::query()->where('status', 'dispatched')->where('dispatched_at', '<', now()->subDay())->count()],
            ['label' => 'فروقات تحصيل مفتوحة للمراجعة', 'count' => CourierFinancialAdjustment::query()->whereIn('kind', ['shortage', 'overcollection'])->whereIn('status', ['pending', 'reviewed_unresolved'])->count()],
        ];

        $courierCollections = Courier::query()->with(['treasuryAccounts' => fn ($query) => $query->where('balance', '>', 0)])
            ->whereHas('treasuryAccounts', fn ($query) => $query->where('balance', '>', 0))
            ->orderBy('name')->get();
        $collectionBatches = DeliveryBatch::query()->with(['courier', 'settlements', 'financialAdjustments'])
            ->withCount(['assignments as delivered_count' => fn ($query) => $query->where('status', 'confirmed'),
                'assignments as pending_count' => fn ($query) => $query->whereIn('status', ['prepared', 'dispatched', 'reported'])])
            ->where('status', 'dispatched')->latest('id')->limit(30)->get();

        return view('livewire.admin.delivery.index', [
            'orders' => $orders, 'picking' => $picking,
            'couriers' => Courier::query()->where('is_active', true)->orderBy('name')->get(),
            'areas' => ShippingArea::query()->where('is_active', true)->orderBy('name')->get(),
            'methods' => ShippingMethod::query()->where('is_active', true)->orderBy('name')->get(),
            'batches' => DeliveryBatch::query()->with('courier')->withCount('assignments')->latest('id')->limit(15)->get(),
            'counts' => Order::query()->selectRaw('status, COUNT(*) total')->groupBy('status')->pluck('total', 'status'),
            'awaitingProcurement' => $awaitingProcurement,
            'preparedCount' => DeliveryAssignment::query()->where('status', 'prepared')->count(),
            'draftBatchCount' => DeliveryBatch::query()->where('status', 'draft')->count(),
            'pendingReviewCount' => DeliveryAssignment::query()->where('status', 'reported')->count(),
            'returnedParcelCount' => DeliveryAssignment::query()->where('status', 'received')->count(),
            'overdueCount' => DeliveryAssignment::query()->where('status', 'dispatched')->where('dispatched_at', '<', now()->subDay())->count(),
            'custody' => $custody,
            'courierCollections' => $courierCollections,
            'collectionBatches' => $collectionBatches,
            'warnings' => array_values(array_filter($warnings, fn (array $warning): bool => $warning['count'] > 0)),
            'attentionBatches' => DeliveryBatch::query()->with('courier')->whereHas('assignments', fn ($query) => $query
                ->whereIn('status', ['reported', 'failed', 'quarantined'])
                ->orWhere(fn ($query) => $query->where('status', 'dispatched')->where('dispatched_at', '<', now()->subDay())))
                ->latest('id')->limit(20)->get(),
        ])->layout('layouts.app', ['title' => 'عمليات التوصيل']);
    }
}
