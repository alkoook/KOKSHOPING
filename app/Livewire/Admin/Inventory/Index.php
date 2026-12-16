<?php

namespace App\Livewire\Admin\Inventory;

use App\Enums\AccountType;
use App\Enums\InventoryMovementType;
use App\Models\Account;
use App\Models\InventoryLevel;
use App\Models\ProductVariant;
use App\Models\Warehouse;
use App\Services\InventoryService;
use App\Services\InventoryValuationService;
use App\Services\UserFacingMessage;
use DomainException;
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

    public string $adjustmentKey = '';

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

    public ?int $openingLevelId = null;

    public string $openingQuantity = '';

    public string $openingUnitCost = '';

    public string $openingAccountId = '';

    public string $openingDate = '';

    public string $openingNote = '';

    public string $openingKey = '';

    /** @var array<string, mixed> */
    public array $valuationReconciliation = [];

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
        $this->adjustmentKey = (string) Str::uuid();
        $this->movementType = InventoryMovementType::Adjustment->value;
    }

    public function openValuation(int $levelId): void
    {
        abort_unless(auth()->user()->can('inventory.adjust') && auth()->user()->can('accounting.accounts.manage') && auth()->user()->can('accounting.control-accounts.post'), 403);
        $level = InventoryLevel::query()->findOrFail($levelId);
        if ($level->valuation_quantity !== null) {
            $this->addError('openingLevelId', 'هذا الرصيد مقوّم مسبقاً؛ لا يمكن افتتاحه مرة ثانية.');

            return;
        }

        $this->openingLevelId = $level->id;
        $this->openingQuantity = (string) $level->quantity;
        $this->openingUnitCost = '';
        $this->openingAccountId = '';
        $this->openingDate = today()->toDateString();
        $this->openingNote = '';
        $this->openingKey = (string) Str::uuid();
    }

    public function approveOpening(InventoryValuationService $valuation): void
    {
        abort_unless(auth()->user()->can('inventory.adjust') && auth()->user()->can('accounting.accounts.manage') && auth()->user()->can('accounting.control-accounts.post'), 403);
        $validated = $this->validate([
            'openingLevelId' => ['required', 'integer', 'exists:inventory_levels,id'],
            'openingQuantity' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'openingUnitCost' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'openingAccountId' => ['required', 'integer', 'exists:accounts,id'],
            'openingDate' => ['required', 'date_format:Y-m-d'],
            'openingNote' => ['required', 'string', 'min:10', 'max:2000'],
            'openingKey' => ['required', 'uuid'],
        ]);

        try {
            $valuation->open(
                InventoryLevel::query()->findOrFail($validated['openingLevelId']),
                (string) $validated['openingQuantity'],
                (string) $validated['openingUnitCost'],
                Account::query()->findOrFail($validated['openingAccountId']),
                auth()->user(),
                $validated['openingDate'],
                $validated['openingNote'],
                $validated['openingKey'],
            );
        } catch (DomainException $exception) {
            $this->addError('openingUnitCost', UserFacingMessage::fromException($exception));

            return;
        }

        $this->reset(['openingLevelId', 'openingQuantity', 'openingUnitCost', 'openingAccountId', 'openingDate', 'openingNote', 'openingKey']);
        $this->dispatch('kok-toast', type: 'success', message: 'اعتُمد الرصيد الافتتاحي وقُيّد أصل المخزون في الأستاذ.');
    }

    public function reconcileValuation(InventoryValuationService $valuation): void
    {
        abort_unless(auth()->user()->can('accounting.accounts.manage'), 403);
        try {
            $this->valuationReconciliation = $valuation->reconcile();
        } catch (DomainException $exception) {
            $this->addError('valuationReconciliation', UserFacingMessage::fromException($exception));
        }
    }

    public function adjust(InventoryService $inventory, InventoryValuationService $valuation): void
    {
        abort_unless(auth()->user()->can('inventory.adjust'), 403);
        $validated = $this->validate([
            'adjustVariantId' => ['required', 'exists:product_variants,id'],
            'adjustWarehouseId' => ['required', 'exists:warehouses,id'],
            'quantityChange' => ['required', 'numeric', 'not_in:0', 'decimal:0,4'],
            'adjustmentNotes' => ['required', 'string', 'max:1000'],
            'movementType' => ['required', Rule::in([InventoryMovementType::Adjustment->value, InventoryMovementType::Damage->value, InventoryMovementType::Loss->value])],
            'adjustmentKey' => ['required', 'uuid'],
        ]);

        if (in_array($validated['movementType'], [InventoryMovementType::Damage->value, InventoryMovementType::Loss->value], true)
            && bccomp($validated['quantityChange'], '0', 4) > 0) {
            $this->addError('quantityChange', 'حركات التالف والفاقد يجب أن تكون سالبة.');

            return;
        }

        try {
            $variant = ProductVariant::query()->findOrFail($validated['adjustVariantId']);
            $warehouse = Warehouse::query()->findOrFail($validated['adjustWarehouseId']);
            $type = InventoryMovementType::from($validated['movementType']);
            $level = InventoryLevel::query()->where('warehouse_id', $warehouse->id)->where('product_variant_id', $variant->id)->firstOrFail();
            if ($level->valuation_quantity !== null && in_array($type, [InventoryMovementType::Damage, InventoryMovementType::Loss], true)) {
                $valuation->writeOff($variant, $warehouse, bcmul($validated['quantityChange'], '-1', 4), $type, $validated['adjustmentNotes'], auth()->user(), $validated['adjustmentKey']);
            } else {
                $inventory->adjust($variant, $warehouse, $validated['quantityChange'], $type,
                    actor: auth()->user(), notes: $validated['adjustmentNotes'], idempotencyKey: $validated['adjustmentKey']);
            }
        } catch (DomainException $exception) {
            $this->addError('quantityChange', UserFacingMessage::fromException($exception));

            return;
        }

        $this->reset(['adjustVariantId', 'adjustWarehouseId', 'quantityChange', 'adjustmentNotes']);
        $this->adjustmentKey = (string) Str::uuid();
        $this->dispatch('kok-toast', type: 'success', message: 'تم تسجيل حركة المخزون وقيد الخسارة عند وجود تقييم.');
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
            ->with([
                'warehouse:id,name',
                'variant' => fn ($query) => $query->withTrashed()->select('id', 'product_id', 'sku', 'barcode', 'deleted_at'),
                'variant.product' => fn ($query) => $query->withTrashed()->select('id', 'name', 'deleted_at'),
            ])
            ->when($this->warehouseId !== '', fn ($query) => $query->where('warehouse_id', $this->warehouseId))
            ->when($this->lowOnly, fn ($query) => $query->whereColumn('quantity', '<=', 'reorder_point'))
            ->when($this->search !== '', fn ($query) => $query->whereHas('variant', fn ($query) => $query->where('sku', 'like', '%'.$this->search.'%')->orWhere('barcode', 'like', '%'.$this->search.'%')->orWhereHas('product', fn ($query) => $query->where('name', 'like', '%'.$this->search.'%'))))
            ->orderBy('quantity')->orderBy('id')->paginate(20);

        return view('livewire.admin.inventory.index', [
            'levels' => $levels,
            'warehouses' => Warehouse::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'openingAccounts' => Account::query()->where('type', AccountType::Equity)->where('is_active', true)->where('allows_posting', true)->where('is_control_account', false)->whereDoesntHave('children')->orderBy('code')->get(['id', 'code', 'name']),
        ])->layout('layouts.app', ['title' => 'المخزون']);
    }
}
