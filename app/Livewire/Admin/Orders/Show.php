<?php

namespace App\Livewire\Admin\Orders;

use App\Enums\FundOwnership;
use App\Enums\PaymentAttemptStatus;
use App\Enums\TreasuryAccountType;
use App\Models\Currency;
use App\Models\Order;
use App\Models\Supplier;
use App\Models\TreasuryAccount;
use App\Services\CodCollectionService;
use App\Services\OrderService;
use App\Services\StorefrontAdvanceRefundService;
use App\Services\StorefrontPaymentService;
use App\Services\SupplierFulfillmentService;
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

    public string $rejectionReason = '';

    public string $inspectionNotes = '';

    public string $codReceiptReference = '';

    public string $courierTreasuryAccountId = '';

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
            $this->addError('refundTransferReference', $exception->getMessage());
        }
    }

    public function collectCod(CodCollectionService $collections): void
    {
        abort_unless(auth()->user()->can('orders.update'), 403);
        $validated = $this->validate([
            'courierTreasuryAccountId' => ['required', 'integer', 'exists:treasury_accounts,id'],
            'codReceiptReference' => ['required', 'string', 'min:4', 'max:255'],
        ]);

        try {
            $collections->collect(
                $this->order,
                TreasuryAccount::query()->findOrFail((int) $validated['courierTreasuryAccountId']),
                auth()->user(),
                $validated['codReceiptReference'],
            );
            $this->order->refresh();
            $this->dispatch('kok-toast', type: 'success', message: 'سُجل التحصيل في عهدة المندوب. سَوِّ المبلغ عند استلامه فعلياً.');
        } catch (DomainException $exception) {
            $this->addError('codReceiptReference', $exception->getMessage());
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
            $this->addError('inspectionNotes', $exception->getMessage());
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
            $this->addError('payment', $exception->getMessage());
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
            $this->addError('payment', $exception->getMessage());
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
            $key.'.denomination' => ['nullable', 'in:old,new'],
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

            $this->addError('procurement', $exception->getMessage());
        }
    }

    public function render(): View
    {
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
            'salesInvoice',
            'payments.creator',
            'statusHistory.actor',
        ]);

        foreach ($this->order->items as $item) {
            $this->procurementInputs[$item->id]['idempotency_key'] ??= (string) Str::uuid();
            $this->procurementInputs[$item->id]['purchased_at'] ??= now()->format('Y-m-d\TH:i');
        }

        return view('livewire.admin.orders.show', [
            'pendingPaymentAttempts' => $this->order->paymentAttempts->where('status', PaymentAttemptStatus::PendingVerification),
            'currencies' => Currency::query()->where('is_active', true)->orderBy('code')->get(['code', 'name']),
            'suppliers' => Supplier::query()->where('status', 'active')->orderBy('name')->get(['id', 'name']),
            'courierAccounts' => TreasuryAccount::query()
                ->where('type', TreasuryAccountType::Courier)
                ->where('fund_ownership', FundOwnership::Platform)
                ->where('currency_code', $this->order->currency)
                ->where('is_active', true)
                ->orderBy('name')->get(['id', 'name', 'currency_code']),
        ])->layout('layouts.app', ['title' => $this->order->order_number]);
    }
}
