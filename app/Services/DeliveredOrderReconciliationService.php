<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Enums\FinancialPeriodStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\SypDenomination;
use App\Enums\TreasuryAccountType;
use App\Models\AuditLog;
use App\Models\DeliveryCompanyCollection;
use App\Models\FinancialPeriod;
use App\Models\OpenItem;
use App\Models\Order;
use App\Models\SettlementPayment;
use App\Models\ShippingMethod;
use App\Models\StockMovement;
use App\Models\TreasuryAccount;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

class DeliveredOrderReconciliationService
{
    public function __construct(
        private InvoiceCreationService $invoices,
        private SalesInvoiceService $sales,
        private PaymentService $payments,
        private DeliveryCompanyReceivableService $companies,
        private AuditService $audit,
        private OrderDeliveryCollectionService $collections,
    ) {}

    /** @return array<string, mixed> */
    public function inspect(Order $order): array
    {
        $invoice = $order->salesInvoice;
        $item = $invoice === null ? null : OpenItem::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->first();
        $movements = StockMovement::query()->where(function ($query) use ($order, $invoice): void {
            $query->where(fn ($query) => $query->where('reference_type', $order->getMorphClass())->where('reference_id', $order->id));
            if ($invoice !== null) {
                $query->orWhere(fn ($query) => $query->where('reference_type', $invoice->getMorphClass())->where('reference_id', $invoice->id));
            }
        })->count();
        $classes = [match (true) {
            $invoice === null => 'A', $invoice->status === DocumentStatus::Draft => 'B',
            $invoice->payment_status === PaymentStatus::Paid => 'E',
            $invoice->payment_status === PaymentStatus::PartiallyPaid => 'D', default => 'C',
        }];
        $advances = $order->customer_id === null ? '0.0000' : (string) SettlementPayment::query()
            ->where('party_type', $order->customer->getMorphClass())->where('party_id', $order->customer_id)
            ->where('currency_code', $order->currency)->where('direction', 'receipt')->whereIn('status', ['posted', 'partially_applied'])->sum('unapplied_amount');
        $collections = (string) DeliveryCompanyCollection::query()->where('order_id', $order->id)->sum('normalized_amount');
        if (bccomp($advances, '0', 4) > 0 || bccomp($collections, '0', 4) > 0) {
            $classes[] = 'F';
        }
        if ($invoice !== null && ($invoice->returns()->exists() || $invoice->discounts()->exists() || $invoice->status === DocumentStatus::Cancelled)) {
            $classes[] = 'G';
        }
        $classes[] = 'H';
        $periods = FinancialPeriod::query()->whereDate('starts_on', '<=', $order->fulfilled_at?->toDateString() ?? today()->toDateString())
            ->whereDate('ends_on', '>=', $order->fulfilled_at?->toDateString() ?? today()->toDateString())->get();
        if ($periods->count() !== 1 || $periods->first()?->status !== FinancialPeriodStatus::Open) {
            $classes[] = 'I';
        }
        if ($movements > 0) {
            $classes[] = 'J';
        }

        return [
            'order_id' => $order->id, 'order_number' => $order->order_number,
            'delivered_at' => $order->fulfilled_at?->toDateTimeString(), 'categories' => $classes,
            'order_amount' => (string) $order->grand_total, 'currency' => $order->currency,
            'invoice_number' => $invoice?->invoice_number, 'invoice_amount' => $invoice?->grand_total,
            'historical_denomination' => $invoice?->syp_denomination?->value,
            'discounts' => $invoice === null ? (string) $order->discount_total : bcadd((string) $invoice->discount_total, (string) $invoice->discounts()->where('status', DocumentStatus::Posted)->sum('amount'), 4),
            'shipping' => $invoice?->shipping_total ?? $order->shipping_total, 'received' => $invoice?->paid_total ?? '0.0000',
            'available_customer_advances' => $advances, 'courier_collections' => $collections,
            'outstanding_normalized' => $item?->outstanding_amount, 'inventory_movements' => $movements,
            'periods' => $periods->map(fn (FinancialPeriod $period): array => ['name' => $period->name, 'status' => $period->status->value])->all(),
            'proposed_operation' => $invoice?->payment_status === PaymentStatus::Paid && $item !== null && bccomp((string) $item->outstanding_amount, '0', 4) === 0
                ? 'مراجعة التطابق فقط — لا تحصيل جديد' : 'يتطلب إثبات القبض وتحديد جهته وتاريخه ومراجعة المخزون قبل التطبيق',
            'proposed_receiver' => $order->shipping_method_id === null ? null : ShippingMethod::query()->with('deliveryCompany')->find($order->shipping_method_id)?->deliveryCompany?->name,
        ];
    }

    /** @param array<string, mixed> $evidence
     * @return array<string, mixed>
     */
    public function apply(Order $order, array $evidence, User $actor, string $batch): array
    {
        if (! in_array(config('kokshoping.installation'), ['branch1', 'branch2'], true)
            || ! $actor->is_active || ! $actor->can('orders.reconcile') || ! $actor->can('orders.update') || ! $actor->can('sales.create') || ! Str::isUuid($batch)) {
            throw new DomainException('تسوية الطلبات التاريخية تحتاج تفويضاً صريحاً ومعرّف دفعة صالحاً.');
        }
        $data = validator($evidence, [
            'order_id' => ['required', 'integer', 'in:'.$order->id], 'reference' => ['required', 'string', 'min:5', 'max:500'],
            'amount' => ['required', 'regex:/^\d{1,10}(?:\.\d{1,4})?$/'], 'currency' => ['required', 'in:'.$order->currency],
            'collected_at' => ['required', 'date_format:Y-m-d H:i:s'], 'method' => ['required', 'in:cash,card,bank_transfer,wallet,sham_cash,cash_on_delivery'],
            'treasury_id' => ['nullable', 'integer'], 'custody' => ['required', 'boolean'],
        ])->validate();
        ksort($data);
        $fingerprint = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($order, $data, $actor, $batch, $fingerprint): array {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            $previous = AuditLog::query()->where('subject_type', $locked->getMorphClass())->where('subject_id', $locked->id)
                ->where('event', 'order.historical_delivery_reconciled')->first();
            if ($previous !== null) {
                if (($previous->context['evidence_sha256'] ?? null) !== $fingerprint) {
                    throw new DomainException('سُويت عملية هذا الطلب سابقاً بإثبات مختلف؛ استخدم إجراء التصحيح المعتمد ولا تكرر القبض.');
                }

                return ['result' => 'already_processed', 'order_id' => $locked->id];
            }
            if ($locked->status !== OrderStatus::Delivered || $locked->fulfilled_at === null) {
                throw new DomainException('هذا الإجراء مخصص لطلب مسلّم بتاريخ موثق؛ لا يعدّل حالات الطلبات.');
            }
            $collectedAt = CarbonImmutable::parse($data['collected_at'], config('app.business_timezone'));
            if ($collectedAt->isFuture()) {
                throw new DomainException('لا يمكن تسجيل قبض بتاريخ مستقبلي.');
            }
            $before = $this->inspect($locked);
            if (StockMovement::query()->where('reference_type', $locked->getMorphClass())->where('reference_id', $locked->id)->exists()) {
                throw new DomainException('توجد حركة مخزون تاريخية باسم الطلب؛ راجع ربط المخزون والتكلفة قبل التسوية.');
            }
            $invoice = $locked->salesInvoice()->lockForUpdate()->first();
            if ($invoice?->returns()->exists() || $invoice?->status === DocumentStatus::Cancelled) {
                throw new DomainException('الطلب ذو المرتجع أو الفاتورة الملغاة يحتاج تسوية استثنائية؛ لن يعاد إحياؤه.');
            }
            if ($invoice === null || $invoice->status === DocumentStatus::Draft) {
                if (! $locked->fulfilled_at->isToday() || $before['inventory_movements'] > 0) {
                    throw new DomainException('إنشاء أو اعتماد الفاتورة التاريخية يحتاج مراجعة تاريخية للمخزون والتكلفة؛ لن يعاد خصمه تلقائياً.');
                }
                $invoice ??= $this->invoices->createFromDeliveredOrder($locked, $actor);
                $invoice = $this->sales->post($invoice, $actor, true);
            } else {
                $invoice = $this->sales->post($invoice, $actor, true);
            }
            $this->collections->applyAdvances($invoice, $actor, $collectedAt->toDateString());
            $item = $this->payments->assertInvoiceBalance($invoice->refresh());
            if (bccomp((string) $item->outstanding_amount, $data['amount'], 4) !== 0) {
                throw new DomainException('مبلغ إثبات التحصيل لا يطابق المتبقي المحاسبي الحالي؛ راجع المقدمات والخصومات والدفعات.');
            }
            $key = Uuid::uuid5(Uuid::NAMESPACE_DNS, 'historical-delivery:'.$locked->id)->toString();
            if (bccomp($data['amount'], '0', 4) > 0) {
                if ($collectedAt->toDateString() < $item->recognized_on->toDateString()) {
                    throw new DomainException('القبض السابق لاعتماد الفاتورة يجب مراجعته كمقدم عميل؛ لن يسجل قبضاً لاحقاً مصطنعاً.');
                }
                $denomination = $invoice->currency === 'SYP' ? SypDenomination::New : null;
                if ($data['custody']) {
                    if ($data['method'] !== PaymentMethod::CashOnDelivery->value || ! empty($data['treasury_id'])) {
                        throw new DomainException('تحصيل الشركة يبقى في ذمتها ولا يسجل في خزينة المتجر.');
                    }
                    $this->companies->collect($locked, $data['amount'], $denomination, $actor, $key, $data['collected_at']);
                } else {
                    $treasury = TreasuryAccount::query()->lockForUpdate()->find($data['treasury_id'] ?? null);
                    $method = PaymentMethod::from($data['method']);
                    $matches = match ($treasury?->type) {
                        TreasuryAccountType::Cashbox => in_array($method, [PaymentMethod::Cash, PaymentMethod::CashOnDelivery], true),
                        TreasuryAccountType::Wallet => in_array($method, [PaymentMethod::Wallet, PaymentMethod::ShamCash], true),
                        TreasuryAccountType::Bank => in_array($method, [PaymentMethod::Card, PaymentMethod::BankTransfer], true), default => false,
                    };
                    if (! $matches || $treasury?->currency_code !== $invoice->currency) {
                        throw new DomainException('حدد خزينة القبض الفعلية المطابقة للعملة والطريقة في إثبات التسوية.');
                    }
                    $this->payments->registerInvoicePayment($invoice, $treasury, $data['amount'], $method, $actor, $data['collected_at'], $key, $denomination, $data['reference'], 'تسوية تحصيل تاريخي مثبت للطلب '.$locked->order_number);
                }
            }
            $item = $this->payments->assertInvoiceBalance($invoice->refresh());
            if (bccomp((string) $item->outstanding_amount, '0', 4) !== 0 || $invoice->payment_status !== PaymentStatus::Paid) {
                throw new DomainException('لم تكتمل التسوية؛ ألغيت العملية دون تغيير تاريخ الطلب.');
            }
            $locked->update(['payment_status' => PaymentStatus::Paid]);
            $after = $this->inspect($locked->fresh());
            $this->audit->record('order.historical_delivery_reconciled', $locked, $actor, oldValues: $before, newValues: $after,
                context: ['batch_id' => $batch, 'evidence_sha256' => $fingerprint, 'evidence' => $data], request: request());

            return ['result' => 'reconciled', 'order_id' => $locked->id, 'before' => $before, 'after' => $after];
        }, attempts: 3);
    }
}
