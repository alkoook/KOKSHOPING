<?php

namespace App\Livewire\Admin\Orders;

use App\Enums\FundOwnership;
use App\Enums\OrderStatus;
use App\Enums\PaymentAttemptStatus;
use App\Enums\SypDenomination;
use App\Enums\TreasuryAccountType;
use App\Models\Currency;
use App\Models\Order;
use App\Models\Supplier;
use App\Models\TreasuryAccount;
use App\Services\CodCollectionService;
use App\Services\OrderDeliveryCollectionService;
use App\Services\OrderDiscountAdjustmentService;
use App\Services\OrderService;
use App\Services\StorefrontAdvanceRefundService;
use App\Services\StorefrontPaymentService;
use App\Services\SupplierFulfillmentService;
use App\Services\UserFacingMessage;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Component;
use Livewire\WithFileUploads;

class Show extends Component
{
    use WithFileUploads;

    public Order $order;

    public string $discountType = '';

    public string $discountValue = '';

    public string $discountReason = '';

    public string $discountRequestKey = '';

    public string $rejectionReason = '';

    public function adjustDiscount(OrderDiscountAdjustmentService $adjustments): void
    {
        abort_unless(auth()->user()->can('orders.update') && auth()->user()->can('sales.create'), 403);
        $data = $this->validate([
            'discountType' => ['required', 'in:fixed,percentage,final_total'],
            'discountValue' => ['required', 'regex:/^\d{1,10}(?:\.\d{1,4})?$/'],
            'discountReason' => ['required', 'string', 'min:5', 'max:500'],
            'discountRequestKey' => ['required', 'uuid'],
        ]);

        try {
            $this->order = $adjustments->adjust($this->order, auth()->user(), $data['discountType'], $data['discountValue'], $data['discountReason'], $data['discountRequestKey']);
            $this->reset('discountType', 'discountValue', 'discountReason');
            $this->discountRequestKey = (string) Str::uuid();
            $this->dispatch('kok-toast', type: 'success', message: 'تم تعديل خصم الطلب وتحديث الإجمالي مع حفظ سبب التعديل.');
        } catch (DomainException $exception) {
            $this->addError('discountValue', UserFacingMessage::fromException($exception));
            $this->dispatch('kok-toast', type: 'error', message: UserFacingMessage::fromException($exception));
        }
    }

    public function changeStatus(string $status, OrderService $orders): void
    {
        abort_unless(auth()->user()->can('orders.update'), 403);
        $next = OrderStatus::tryFrom($status);
        abort_if($next === null, 422);
        abort_if($next === OrderStatus::Delivered && ! auth()->user()->can('sales.create'), 403);

        try {
            $this->order = $orders->transition($this->order, $next, auth()->user());
            $this->dispatch('kok-toast', type: 'success', message: 'تم تحديث مرحلة الطلب.');
        } catch (DomainException $exception) {
            $this->addError('orderStatus', UserFacingMessage::fromException($exception));
            $this->dispatch('kok-toast', type: 'error', message: UserFacingMessage::fromException($exception));
        }
    }

    public string $inspectionNotes = '';

    public string $codAmount = '';

    public string $codTreasuryAccountId = '';

    public string $codDenomination = 'new';

    public string $codRequestKey = '';

    public string $refundTransferReference = '';

    public bool $refundTransferConfirmed = false;

    public function confirmAdvanceRefund(StorefrontAdvanceRefundService $refunds): void
    {
        abort_unless(auth()->user()->can('orders.update') && auth()->user()->can('accounting.payments.manage') && auth()->user()->can('accounting.treasury.manage'), 403);
        $validated = $this->validate([
            'refundTransferReference' => ['required', 'string', 'min:4', 'max:255'],
            'refundTransferConfirmed' => ['accepted'],
        ]);

        try {
            $refunds->confirmExternalRefund($this->order, auth()->user(), $validated['refundTransferReference'], $this->refundTransferConfirmed);
            $this->order->refresh();
            $this->dispatch('kok-toast', type: 'success', message: 'سُجل استرداد المقدم بعد تأكيد التحويل الخارجي.');
        } catch (DomainException $exception) {
            $this->addError('refundTransferReference', UserFacingMessage::fromException($exception));
        }
    }

    public function collectCod(CodCollectionService $collections): void
    {
        abort_unless(auth()->user()->can('orders.update'), 403);
        $validated = $this->validate([
            'codAmount' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'codTreasuryAccountId' => ['required', 'integer', 'exists:treasury_accounts,id'],
            'codDenomination' => ['nullable', 'in:new'],
            'codRequestKey' => ['required', 'uuid'],
        ]);

        try {
            $account = TreasuryAccount::query()->where('type', TreasuryAccountType::Cashbox)
                ->where('fund_ownership', FundOwnership::Platform)
                ->where('currency_code', $this->order->currency)
                ->where('is_active', true)
                ->findOrFail((int) $validated['codTreasuryAccountId']);
            $denomination = $this->order->currency === 'SYP' ? SypDenomination::New : null;
            $collections->deliverAndCollectForStore($this->order, $account, $validated['codAmount'], auth()->user(), $validated['codRequestKey'], $denomination);
            $this->order->refresh();
            $this->codRequestKey = (string) Str::uuid();
            $this->codAmount = '';
            $this->dispatch('kok-toast', type: 'success', message: 'سُجل القبض الفعلي في صندوق المتجر.');
        } catch (DomainException $exception) {
            $this->addError('codAmount', UserFacingMessage::fromException($exception));
        }
    }

    public function confirmFailedShipmentReceipt(OrderService $orders): void
    {
        abort_unless(auth()->user()->can('orders.update'), 403);
        $validated = $this->validate(['inspectionNotes' => ['required', 'string', 'min:10', 'max:1000']]);

        try {
            $this->order = $orders->confirmFailedShipmentReceipt($this->order, auth()->user(), 'sellable', $validated['inspectionNotes']);
            $this->reset('inspectionNotes');
            $this->dispatch('kok-toast', type: 'success', message: 'تم اعتماد الاستلام والفحص وتحرير الحجز.');
        } catch (DomainException $exception) {
            $this->addError('inspectionNotes', UserFacingMessage::fromException($exception));
        }
    }

    /** @var array<int, array<string, mixed>> */
    public array $procurementInputs = [];

    public function verifyPayment(int $attemptId, StorefrontPaymentService $payments): void
    {
        abort_unless(auth()->user()->can('orders.update'), 403);
        $attempt = $this->order->paymentAttempts()->findOrFail($attemptId);

        try {
            $payments->verify($attempt, auth()->user());
            $this->order->refresh();
            session()->flash('success', 'تم تأكيد دفعة Sham Cash.');
            $this->dispatch('kok-toast', type: 'success', message: 'تم تأكيد دفعة Sham Cash.');
        } catch (DomainException $exception) {
            $this->addError('payment', UserFacingMessage::fromException($exception));
        }
    }

    public function rejectPayment(int $attemptId, StorefrontPaymentService $payments): void
    {
        abort_unless(auth()->user()->can('orders.update'), 403);
        $validated = $this->validate(['rejectionReason' => ['required', 'string', 'min:4', 'max:500']]);
        $attempt = $this->order->paymentAttempts()->findOrFail($attemptId);

        try {
            $payments->reject($attempt, auth()->user(), $validated['rejectionReason']);
            $this->order->refresh();
            $this->reset('rejectionReason');
            session()->flash('success', 'تم رفض مرجع الدفع وتحديث حالة الطلب.');
            $this->dispatch('kok-toast', type: 'success', message: 'تم رفض مرجع الدفع وتحديث حالة الطلب.');
        } catch (DomainException $exception) {
            $this->addError('payment', UserFacingMessage::fromException($exception));
        }
    }

    public function recordSupplierProcurement(int $itemId, SupplierFulfillmentService $fulfillment): void
    {
        abort_unless(auth()->user()->can('supplier_procurements.manage'), 403);
        $item = $this->order->items()->with('variant.product')->findOrFail($itemId);
        $key = 'procurementInputs.'.$itemId;
        $validated = $this->validate([
            $key.'.idempotency_key' => ['required', 'uuid'],
            $key.'.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            $key.'.unit_cost' => ['required', 'numeric', 'min:0', 'decimal:0,4'],
            $key.'.currency' => ['required', 'string', 'size:3', 'exists:currencies,code'],
            $key.'.denomination' => ['nullable', 'in:new'],
            $key.'.supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
            $key.'.purchased_at' => ['required', 'date_format:Y-m-d\\TH:i'],
            $key.'.reference' => ['nullable', 'string', 'max:255'],
            $key.'.notes' => ['nullable', 'string', 'max:2000'],
            $key.'.receipt' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240'],
        ], [
            'required' => 'حقل :attribute مطلوب.',
            'uuid' => 'تعذر التحقق من محاولة التسجيل. أعد تحميل الصفحة.',
            'numeric' => 'أدخل رقماً صالحاً في :attribute.',
            'gt' => 'يجب أن تكون :attribute أكبر من صفر.',
            'decimal' => 'استخدم أربع منازل عشرية كحد أقصى في :attribute.',
            'min' => 'القيمة المدخلة في :attribute غير صالحة.',
            'max' => 'القيمة أو الملف في :attribute يتجاوز الحد المسموح.',
            'size' => 'أدخل رمز عملة صحيحاً في :attribute.',
            'exists' => 'القيمة المختارة في :attribute غير متاحة.',
            'date_format' => 'أدخل تاريخ الشراء ووقته بصيغة صحيحة.',
            'mimes' => 'أرفق PDF أو صورة JPG أو PNG أو WebP فقط.',
            'file' => 'المرفق غير صالح.',
            'in' => 'الخيار المحدد في :attribute غير صالح.',
            'integer' => 'الخيار المحدد في :attribute غير صالح.',
            'string' => 'القيمة المدخلة في :attribute غير صالحة.',
        ], [
            $key.'.quantity' => 'الكمية المشتراة',
            $key.'.unit_cost' => 'تكلفة الوحدة',
            $key.'.currency' => 'العملة',
            $key.'.denomination' => 'فئة الليرة',
            $key.'.supplier_id' => 'المورد',
            $key.'.purchased_at' => 'وقت الشراء',
            $key.'.reference' => 'مرجع الإيصال',
            $key.'.notes' => 'الملاحظات',
            $key.'.receipt' => 'المستند',
        ]);
        $data = $validated['procurementInputs'][$itemId];
        $receiptPath = null;

        if (($data['receipt'] ?? null) !== null) {
            $receiptPath = $data['receipt']->store('supplier-receipts', 'local');
        }

        try {
            $procurement = $fulfillment->recordProcurement($item, [
                'idempotency_key' => $data['idempotency_key'],
                'quantity' => (string) $data['quantity'],
                'unit_cost' => (string) $data['unit_cost'],
                'currency' => $data['currency'],
                'denomination' => $data['denomination'] ?? null,
                'supplier_id' => isset($data['supplier_id']) ? (int) $data['supplier_id'] : null,
                'purchased_at' => $data['purchased_at'],
                'reference' => $data['reference'] ?? null,
                'receipt_path' => $receiptPath,
                'notes' => $data['notes'] ?? null,
            ], auth()->user());
            if ($receiptPath !== null && $procurement->private_receipt_path !== $receiptPath) {
                Storage::disk('local')->delete($receiptPath);
            }
            unset($this->procurementInputs[$itemId]['receipt']);
            $this->procurementInputs[$itemId]['idempotency_key'] = (string) Str::uuid();
            session()->flash('success', 'تم تسجيل الشراء الفعلي لهذا البند دون إضافة مخزون مملوك.');
            $this->dispatch('kok-toast', type: 'success', message: 'تم تسجيل الشراء الفعلي لهذا البند دون إضافة مخزون مملوك.');
            $this->order->refresh();
        } catch (DomainException $exception) {
            if ($receiptPath !== null) {
                Storage::disk('local')->delete($receiptPath);
            }

            $this->addError('procurement', UserFacingMessage::fromException($exception));
        }
    }

    public function render(): View
    {
        $this->discountRequestKey = $this->discountRequestKey ?: (string) Str::uuid();
        $this->codRequestKey = $this->codRequestKey ?: (string) Str::uuid();
        $this->order->load([
            'customer',
            'warehouse',
            'items.variant.options.attribute',
            'items.variant.product',
            'items.supplierReservation.availability.supplier',
            'items.supplierReservation.availability.verifier',
            'items.supplierProcurements.supplier',
            'items.supplierProcurements.recorder',
            'paymentAttempts.verifier',
            'salesInvoice.payments.settlementPayment.treasuryAccount',
            'deliveryAssignment',
            'payments.creator',
            'statusHistory.actor',
        ]);

        foreach ($this->order->items as $item) {
            $this->procurementInputs[$item->id]['idempotency_key'] ??= (string) Str::uuid();
            $this->procurementInputs[$item->id]['purchased_at'] ??= now()->format('Y-m-d\TH:i');
        }

        return view('livewire.admin.orders.show', [
            'collectionSummary' => app(OrderDeliveryCollectionService::class)->summary($this->order),
            'pendingPaymentAttempts' => $this->order->paymentAttempts->where('status', PaymentAttemptStatus::PendingVerification),
            'currencies' => Currency::query()->where('is_active', true)->orderBy('code')->get(['code', 'name']),
            'suppliers' => Supplier::query()->where('status', 'active')->orderBy('name')->get(['id', 'name']),
            'storeCashboxes' => TreasuryAccount::query()->where('type', TreasuryAccountType::Cashbox)
                ->where('fund_ownership', FundOwnership::Platform)->where('currency_code', $this->order->currency)
                ->where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ])->layout('layouts.app', ['title' => $this->order->order_number]);
    }
}
