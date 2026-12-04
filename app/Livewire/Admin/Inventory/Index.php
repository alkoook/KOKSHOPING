<?php

namespace App\Livewire\Admin\Inventory;

use App\Enums\InventoryMovementType;
use App\Models\InventoryLevel;
use App\Models\ProductVariant;
use App\Models\Warehouse;
use App\Services\InventoryService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Component;
use Livewire\WithPagination;

class Index extends Component
{
    use WithPagination;

    public string $search = '';

    public string $warehouseId = '';

    public bool $lowOnly = false;

    public ?int $adjustVariantId = null;

    public ?int $adjustWarehouseId = null;

    public string $quantityChange = '';

    public string $adjustmentNotes = '';

    public string $movementType = 'adjustment';

    public string $warehouseName = '';

    public string $warehouseCode = '';

    public string $warehouseAddress = '';

    public bool $showWarehouseForm = false;

    public ?int $transferVariantId = null;

    public ?int $transferSourceWarehouseId = null;

    public ?int $transferDestinationWarehouseId = null;

    public string $transferQuantity = '';

    public string $transferNotes = '';

    public string $transferKey = '';

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'warehouseId', 'lowOnly'], true)) {
            $this->resetPage();
        }
    }

    public function openAdjustment(int $variantId, int $warehouseId): void
    {
        abort_unless(auth()->user()->can('inventory.adjust'), 403);
        $this->adjustVariantId = $variantId;
        $this->adjustWarehouseId = $warehouseId;
        $this->quantityChange = '';
        $this->adjustmentNotes = '';
        $this->movementType = InventoryMovementType::Adjustment->value;
    }

    public function adjust(InventoryService $inventory): void
    {
        abort_unless(auth()->user()->can('inventory.adjust'), 403);
        $validated = $this->validate([
            'adjustVariantId' => ['required', 'exists:product_variants,id'],
            'adjustWarehouseId' => ['required', 'exists:warehouses,id'],
            'quantityChange' => ['required', 'numeric', 'not_in:0', 'decimal:0,4'],
            'adjustmentNotes' => ['required', 'string', 'max:1000'],
            'movementType' => ['required', Rule::in([InventoryMovementType::Adjustment->value, InventoryMovementType::Damage->value, InventoryMovementType::Loss->value])],
        ]);

        if (in_array($validated['movementType'], [InventoryMovementType::Damage->value, InventoryMovementType::Loss->value], true)
            && bccomp($validated['quantityChange'], '0', 4) > 0) {
            $this->addError('quantityChange', 'حركات التالف والفاقد يجب أن تكون سالبة.');

            return;
        }

        $inventory->adjust(
            ProductVariant::query()->findOrFail($validated['adjustVariantId']),
            Warehouse::query()->findOrFail($validated['adjustWarehouseId']),
            $validated['quantityChange'],
            InventoryMovementType::from($validated['movementType']),
            actor: auth()->user(),
            notes: $validated['adjustmentNotes'],
        );

        $this->reset(['adjustVariantId', 'adjustWarehouseId', 'quantityChange', 'adjustmentNotes']);
        session()->flash('success', 'تم تسجيل تسوية المخزون مع حفظ الحركة.');
        $this->dispatch('kok-toast', type: 'success', message: 'تم تسجيل تسوية المخزون مع حفظ الحركة.');
    }

    public function createWarehouse(): void
    {
        abort_unless(auth()->user()->can('inventory.adjust'), 403);
        $validated = $this->validate([
            'warehouseName' => ['required', 'string', 'max:255'],
            'warehouseCode' => ['required', 'string', 'max:40', 'unique:warehouses,code'],
            'warehouseAddress' => ['nullable', 'string', 'max:2000'],
        ]);
        $warehouse = Warehouse::query()->create([
            'name' => $validated['warehouseName'], 'code' => strtoupper($validated['warehouseCode']),
            'address' => $validated['warehouseAddress'] ?: null, 'is_active' => true,
        ]);

        ProductVariant::query()->where('is_active', true)->select('id')->chunkById(500, function ($variants) use ($warehouse): void {
            $now = now();
            InventoryLevel::query()->insertOrIgnore($variants->map(fn ($variant): array => [
                'warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id, 'quantity' => 0,
                'reserved_quantity' => 0, 'reorder_point' => 0, 'created_at' => $now, 'updated_at' => $now,
            ])->all());
        });
        $this->reset(['warehouseName', 'warehouseCode', 'warehouseAddress', 'showWarehouseForm']);
        session()->flash('success', 'تم إنشاء المستودع وتهيئة مستويات الأصناف على دفعات.');
        $this->dispatch('kok-toast', type: 'success', message: 'تم إنشاء المستودع وتهيئة مستويات الأصناف على دفعات.');
    }

    public function openTransfer(int $variantId, int $sourceWarehouseId): void
    {
        abort_unless(auth()->user()->can('inventory.adjust'), 403);
        $this->transferVariantId = $variantId;
        $this->transferSourceWarehouseId = $sourceWarehouseId;
        $this->transferDestinationWarehouseId = null;
        $this->transferQuantity = '';
        $this->transferNotes = '';
        $this->transferKey = (string) Str::uuid();
    }

    public function moveStock(InventoryService $inventory): void
    {
        abort_unless(auth()->user()->can('inventory.adjust'), 403);
        $validated = $this->validate([
            'transferVariantId' => ['required', 'exists:product_variants,id'],
            'transferSourceWarehouseId' => ['required', 'exists:warehouses,id'],
            'transferDestinationWarehouseId' => ['required', 'different:transferSourceWarehouseId', 'exists:warehouses,id'],
            'transferQuantity' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'transferNotes' => ['required', 'string', 'max:1000'],
            'transferKey' => ['required', 'uuid'],
        ]);
        $inventory->transfer(
            ProductVariant::query()->findOrFail($validated['transferVariantId']),
            Warehouse::query()->findOrFail($validated['transferSourceWarehouseId']),
            Warehouse::query()->findOrFail($validated['transferDestinationWarehouseId']),
            $validated['transferQuantity'], auth()->user(), $validated['transferNotes'], $validated['transferKey'],
        );
        $this->reset(['transferVariantId', 'transferSourceWarehouseId', 'transferDestinationWarehouseId', 'transferQuantity', 'transferNotes', 'transferKey']);
        session()->flash('success', 'تم نقل المخزون وتسجيل حركتي الخروج والدخول بشكل ذري.');
        $this->dispatch('kok-toast', type: 'success', message: 'تم نقل المخزون وتسجيل حركتي الخروج والدخول بشكل ذري.');
    }

    public function render(): View
    {
        $levels = InventoryLevel::query()
            ->with(['warehouse:id,name', 'variant:id,product_id,sku,barcode', 'variant.product:id,name'])
            ->when($this->warehouseId !== '', fn ($query) => $query->where('warehouse_id', $this->warehouseId))
            ->when($this->lowOnly, fn ($query) => $query->whereColumn('quantity', '<=', 'reorder_point'))
            ->when($this->search !== '', fn ($query) => $query->whereHas('variant', fn ($query) => $query->where('sku', 'like', '%'.$this->search.'%')->orWhere('barcode', 'like', '%'.$this->search.'%')->orWhereHas('product', fn ($query) => $query->where('name', 'like', '%'.$this->search.'%'))))
            ->orderBy('quantity')->orderBy('id')->paginate(20);

        return view('livewire.admin.inventory.index', [
            'levels' => $levels,
            'warehouses' => Warehouse::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ])->layout('layouts.app', ['title' => 'المخزون']);
    }
}
