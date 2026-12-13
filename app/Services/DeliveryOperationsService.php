<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Enums\FulfillmentMode;
use App\Enums\FundOwnership;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\SypDenomination;
use App\Enums\TreasuryAccountType;
use App\Models\Courier;
use App\Models\CourierFinancialAdjustment;
use App\Models\CourierSettlement;
use App\Models\DeliveryAssignment;
use App\Models\DeliveryBatch;
use App\Models\ExpenseCategory;
use App\Models\InventoryLevel;
use App\Models\Order;
use App\Models\SalesInvoice;
use App\Models\ShippingMethod;
use App\Models\TreasuryAccount;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

class DeliveryOperationsService
{
    public function __construct(
        private OrderService $orders,
        private SupplierFulfillmentService $fulfillment,
        private TreasuryService $treasury,
        private AuditService $audit,
        private CurrencyConversionService $conversion,
        private ExpenseDraftService $expenseDrafts,
        private ExpensePostingService $expensePosting,
        private DeliveryCompanyReceivableService $companyReceivables,
    ) {}

    /** @param list<int> $orderIds */
    public function prepare(array $orderIds, User $actor): int
    {
        $this->authorize($actor, 'delivery.dispatch');
        $ids = $this->ids($orderIds);

        return DB::transaction(function () use ($ids, $actor): int {
            $orders = Order::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            if ($orders->count() !== count($ids)) {
                throw new DomainException('تغيرت قائمة الطلبات؛ حدّث الصفحة ثم أعد المحاولة.');
            }
            $this->assertAggregateReservations($orders);
            foreach ($orders as $order) {
                if ($order->status !== OrderStatus::Confirmed || DeliveryAssignment::query()->where('active_order_id', $order->id)->exists()) {
                    throw new DomainException('لا يمكن تجهيز طلب غير مؤكد أو مجهز سابقاً: '.$order->order_number);
                }
                $this->assertDispatchable($order);
                $this->orders->transition($order, OrderStatus::Processing, $actor, 'تجهيز الطلب');
                DeliveryAssignment::query()->create(['order_id' => $order->id, 'active_order_id' => $order->id, 'status' => 'prepared', 'prepared_at' => now(), 'prepared_by' => $actor->id]);
            }

            return $orders->count();
        }, attempts: 3);
    }

    /** @param list<int> $orderIds */
    public function createBatch(Courier $courier, array $orderIds, User $actor, ?string $notes = null): DeliveryBatch
    {
        $this->authorize($actor, 'delivery.dispatch');
        $ids = $this->ids($orderIds);

        return DB::transaction(function () use ($courier, $ids, $actor, $notes): DeliveryBatch {
            $lockedCourier = Courier::query()->lockForUpdate()->findOrFail($courier->id);
            if (! $lockedCourier->is_active) {
                throw new DomainException('المندوب غير نشط.');
            }
            $assignments = DeliveryAssignment::query()->whereIn('active_order_id', $ids)->orderBy('order_id')->lockForUpdate()->get();
            if ($assignments->count() !== count($ids)) {
                throw new DomainException('يجب تجهيز كل الطلبات قبل إنشاء الدفعة.');
            }
            foreach ($assignments as $assignment) {
                if ($assignment->status !== 'prepared' || $assignment->delivery_batch_id !== null) {
                    throw new DomainException('يوجد طلب مكلف أو غير جاهز في التحديد.');
                }
                $order = Order::query()->lockForUpdate()->findOrFail($assignment->order_id);
                if (! in_array($order->status, [OrderStatus::Processing, OrderStatus::Shipped, OrderStatus::FailedDelivery], true)) {
                    throw new DomainException('مرحلة الطلب تغيرت: '.$order->order_number);
                }
                $this->assertDispatchable($order);
                if ($order->shipping_area_id && ! $lockedCourier->areas()->whereKey($order->shipping_area_id)->exists()) {
                    throw new DomainException('منطقة الطلب خارج نطاق المندوب: '.$order->order_number);
                }
            }
            $this->assertAggregateReservations(Order::query()->whereIn('id', $ids)->get());
            $batch = DeliveryBatch::query()->create([
                'batch_number' => 'DLV-'.now()->format('Ymd').'-'.strtoupper(Str::random(8)),
                'courier_id' => $lockedCourier->id, 'created_by' => $actor->id, 'notes' => $notes,
            ]);
            foreach ($assignments as $assignment) {
                $assignment->update(['delivery_batch_id' => $batch->id, 'courier_id' => $lockedCourier->id]);
            }
            $this->audit->record('delivery.batch_created', $batch, $actor, newValues: ['order_ids' => $ids], request: request());

            return $batch;
        }, attempts: 3);
    }

    public function dispatch(DeliveryBatch $batch, User $actor): DeliveryBatch
    {
        $this->authorize($actor, 'delivery.dispatch');

        return DB::transaction(function () use ($batch, $actor): DeliveryBatch {
            $locked = DeliveryBatch::query()->lockForUpdate()->findOrFail($batch->id);
            $assignments = $locked->assignments()->orderBy('order_id')->lockForUpdate()->get();
            if ($locked->status !== 'draft' || $assignments->isEmpty()) {
                throw new DomainException('لا يمكن إرسال دفعة فارغة أو مرسلة سابقاً.');
            }
            $this->assertAggregateReservations(Order::query()->whereIn('id', $assignments->pluck('order_id'))->get());
            foreach ($assignments as $assignment) {
                if ($assignment->status !== 'prepared') {
                    throw new DomainException('دفعة التوصيل تحتوي طلباً غير مجهز.');
                }
                $order = Order::query()->lockForUpdate()->findOrFail($assignment->order_id);
                $this->assertDispatchable($order);
                if ($order->status !== OrderStatus::Shipped) {
                    $this->orders->transition($order, OrderStatus::Shipped, $actor, 'إرسال دفعة '.$locked->batch_number);
                }
                $assignment->update(['status' => 'dispatched', 'dispatched_at' => now()]);
            }
            $locked->update(['status' => 'dispatched', 'dispatched_at' => now()]);
            $this->audit->record('delivery.batch_dispatched', $locked, $actor, request: request());

            return $locked->refresh();
        }, attempts: 3);
    }

    public function reassign(DeliveryAssignment $assignment, Courier $courier, User $actor, string $reason, ?string $rescheduledFor = null): DeliveryBatch
    {
        $this->authorize($actor, 'delivery.dispatch');
        if (mb_strlen(trim($reason)) < 10) {
            throw new DomainException('اشرح سبب إعادة التكليف بعشرة أحرف على الأقل.');
        }

        return DB::transaction(function () use ($assignment, $courier, $actor, $reason, $rescheduledFor): DeliveryBatch {
            $locked = DeliveryAssignment::query()->lockForUpdate()->findOrFail($assignment->id);
            $order = Order::query()->lockForUpdate()->findOrFail($locked->order_id);
            if ($locked->active_order_id !== $order->id || ! in_array($locked->status, ['dispatched', 'failed'], true)
                || ! in_array($order->status, [OrderStatus::Shipped, OrderStatus::FailedDelivery], true)) {
                throw new DomainException('لا يمكن إعادة تكليف طلب مسلّم أو غير موجود لدى مندوب.');
            }
            $newCourier = Courier::query()->lockForUpdate()->findOrFail($courier->id);
            if (! $newCourier->is_active || ($order->shipping_area_id && ! $newCourier->areas()->whereKey($order->shipping_area_id)->exists())) {
                throw new DomainException('المندوب الجديد غير نشط أو لا يخدم منطقة الطلب.');
            }
            $oldCourierId = $locked->courier_id;
            $oldBatchId = $locked->delivery_batch_id;
            $locked->update(['status' => 'reassigned', 'active_order_id' => null]);
            DeliveryAssignment::query()->create([
                'order_id' => $order->id, 'active_order_id' => $order->id,
                'courier_id' => $newCourier->id, 'status' => 'prepared', 'prepared_at' => now(),
                'prepared_by' => $actor->id, 'rescheduled_for' => $rescheduledFor,
            ]);
            $batch = $this->createBatch($newCourier, [$order->id], $actor, trim($reason));
            $this->audit->record('delivery.reassigned', $order, $actor,
                oldValues: ['courier_id' => $oldCourierId, 'batch_id' => $oldBatchId],
                newValues: ['courier_id' => $newCourier->id, 'batch_id' => $batch->id, 'reason' => trim($reason)], request: request());

            return $batch;
        }, attempts: 3);
    }

    public function report(DeliveryAssignment $assignment, User $actor, string $outcome, ?string $amount, ?string $denomination, string $notes, ?string $rescheduledFor = null, ?string $proofPath = null): DeliveryAssignment
    {
        $this->authorize($actor, 'delivery.report');
        if (! in_array($outcome, ['delivered', 'customer_unavailable', 'customer_refused', 'incorrect_address', 'rescheduled', 'returned_to_store', 'other'], true) || mb_strlen(trim($notes)) < 4) {
            throw new DomainException('حدد نتيجة صحيحة وسبباً موثقاً لا يقل عن أربعة أحرف.');
        }
        $scheduledAt = $rescheduledFor === null ? null : CarbonImmutable::parse($rescheduledFor, config('app.business_timezone'));
        if ($outcome === 'rescheduled' && ($scheduledAt === null || $scheduledAt->isPast())) {
            throw new DomainException('حدّد موعداً مستقبلياً لطلب إعادة الجدولة.');
        }
        if ($outcome !== 'rescheduled' && $rescheduledFor !== null) {
            throw new DomainException('موعد إعادة الجدولة متاح لنتيجة التأجيل فقط.');
        }

        return DB::transaction(function () use ($assignment, $actor, $outcome, $amount, $denomination, $notes, $scheduledAt, $proofPath): DeliveryAssignment {
            $locked = DeliveryAssignment::query()->with('order')->lockForUpdate()->findOrFail($assignment->id);
            if ($locked->status !== 'dispatched' || $locked->order->status !== OrderStatus::Shipped) {
                throw new DomainException('هذا الطلب غير متاح لتسجيل نتيجة توصيل جديدة.');
            }
            if (! $actor->can('delivery.dispatch') && ! Courier::query()->where('user_id', $actor->id)->whereKey($locked->courier_id)->exists()) {
                throw new DomainException('لا يمكنك الوصول إلى طلب مندوب آخر.');
            }
            if ($outcome === 'delivered' && $amount !== null && $locked->order->payment_method === PaymentMethod::CashOnDelivery) {
                $normalized = $this->conversion->amount((string) $amount);
                if (bccomp($normalized, '0', 4) <= 0 || ($locked->order->currency === 'SYP' && ! in_array($denomination, ['new', 'old'], true))) {
                    throw new DomainException('سجل المبلغ المحصل وفئة الليرة عند الاقتضاء.');
                }
            }
            if ($outcome === 'delivered' && $locked->order->payment_method !== PaymentMethod::CashOnDelivery && $amount !== null) {
                throw new DomainException('لا يمكن تسجيل تحصيل نقدي لطلب لا يستخدم الدفع عند الاستلام.');
            }
            $locked->update([
                'status' => 'reported', 'outcome' => $outcome, 'reported_at' => now(),
                'reported_amount' => $outcome === 'delivered' && $amount !== null ? $amount : null,
                'reported_currency' => $outcome === 'delivered' ? $locked->order->currency : null,
                'reported_denomination' => $outcome === 'delivered' ? $denomination : null,
                'outcome_notes' => trim($notes),
                'rescheduled_for' => $scheduledAt?->utc()->toDateTimeString(),
                'proof_path' => $proofPath,
            ]);
            $this->audit->record('delivery.outcome_reported', $locked, $actor, newValues: ['outcome' => $outcome, 'amount' => $amount], request: request());

            return $locked->refresh();
        }, attempts: 3);
    }

    public function confirmReport(DeliveryAssignment $assignment, User $actor): DeliveryAssignment
    {
        $this->authorize($actor, 'delivery.confirm');

        return DB::transaction(function () use ($assignment, $actor): DeliveryAssignment {
            $locked = DeliveryAssignment::query()->with(['order', 'courier'])->lockForUpdate()->findOrFail($assignment->id);
            if ($locked->status !== 'reported' || $locked->order->status !== OrderStatus::Shipped) {
                throw new DomainException('لا توجد نتيجة توصيل قابلة للاعتماد.');
            }
            if ($locked->outcome === 'rescheduled') {
                $locked->update(['status' => 'dispatched', 'confirmed_at' => now(), 'confirmed_by' => $actor->id]);
            } elseif ($locked->outcome === 'delivered') {
                if (! $actor->can('sales.create')) {
                    throw new DomainException('اعتماد التسليم يحتاج صلاحية ترحيل البيع.');
                }
                $order = $this->orders->transition($locked->order, OrderStatus::Delivered, $actor, $locked->outcome_notes);
                if ($order->payment_method === PaymentMethod::CashOnDelivery && $locked->reported_amount !== null
                    && $order->shipping_method_id !== null) {
                    if (! ShippingMethod::query()->whereKey($order->shipping_method_id)->whereNotNull('delivery_company_id')->exists()) {
                        throw new DomainException('اربط طريقة الشحن بشركة التوصيل في شاشة ذمم الشركات قبل اعتماد تحصيل COD.');
                    }
                    $this->companyReceivables->collect($order, (string) $locked->reported_amount,
                        $locked->reported_denomination === null ? null : SypDenomination::from($locked->reported_denomination),
                        $actor, Uuid::uuid5(Uuid::NAMESPACE_DNS, 'delivery-company-collection:'.$order->id)->toString());
                }
                $locked->update(['status' => 'confirmed', 'confirmed_at' => now(), 'confirmed_by' => $actor->id]);
            } else {
                $this->orders->transition($locked->order, OrderStatus::FailedDelivery, $actor, $locked->outcome_notes);
                $locked->update(['status' => 'failed', 'confirmed_at' => now(), 'confirmed_by' => $actor->id]);
            }
            $this->audit->record('delivery.outcome_confirmed', $locked, $actor, newValues: ['outcome' => $locked->outcome], request: request());

            return $locked->refresh();
        }, attempts: 3);
    }

    public function inspectReturnedParcel(DeliveryAssignment $assignment, User $actor, string $condition, string $notes): DeliveryAssignment
    {
        $this->authorize($actor, 'delivery.confirm');
        if (! $actor->can('orders.update') || ! in_array($condition, ['sellable', 'quarantined', 'damaged'], true) || mb_strlen(trim($notes)) < 10) {
            throw new DomainException('يلزم تفويض فحص الطلب وتحديد حالة الطرد مع وصف من عشرة أحرف على الأقل.');
        }

        return DB::transaction(function () use ($assignment, $actor, $condition, $notes): DeliveryAssignment {
            $locked = DeliveryAssignment::query()->with('order')->lockForUpdate()->findOrFail($assignment->id);
            if ($locked->status === 'received' && $locked->parcel_condition === $condition && $locked->parcel_inspection_notes === trim($notes)) {
                return $locked;
            }
            if (! in_array($locked->status, ['failed', 'quarantined'], true) || $locked->order->status !== OrderStatus::FailedDelivery
                || ($locked->status === 'quarantined' && $condition === 'quarantined')) {
                throw new DomainException('الطرد غير متاح للاستلام أو سبق حسم فحصه؛ راجع سجل التكليف.');
            }

            $previous = $locked->only(['status', 'parcel_condition', 'parcel_inspection_notes']);
            if ($condition === 'quarantined') {
                $locked->update([
                    'status' => 'quarantined', 'parcel_condition' => 'quarantined',
                    'parcel_received_at' => now(), 'parcel_inspected_at' => now(),
                    'parcel_inspected_by' => $actor->id, 'parcel_inspection_notes' => trim($notes),
                ]);
            } else {
                $this->orders->confirmFailedShipmentReceipt($locked->order, $actor, $condition, $notes);
                $locked->update([
                    'status' => 'received', 'active_order_id' => null, 'parcel_condition' => $condition,
                    'parcel_received_at' => $locked->parcel_received_at ?? now(), 'parcel_inspected_at' => now(),
                    'parcel_inspected_by' => $actor->id, 'parcel_inspection_notes' => trim($notes),
                ]);
            }
            $this->audit->record('delivery.parcel_inspected', $locked, $actor, oldValues: $previous,
                newValues: $locked->only(['status', 'parcel_condition', 'parcel_inspection_notes']), request: request());

            return $locked->refresh();
        }, attempts: 3);
    }

    public function recordFinancialAdjustment(DeliveryBatch $batch, User $actor, string $kind, string $amount, string $currency, ?SypDenomination $denomination, string $reason, string $key, ?ExpenseCategory $category = null): CourierFinancialAdjustment
    {
        $this->authorize($actor, 'delivery.settle');
        if (! in_array($kind, ['fee', 'shortage', 'overcollection'], true) || ! Str::isUuid($key) || mb_strlen(trim($reason)) < 10
            || ($currency === 'SYP') !== ($denomination !== null) || ($kind === 'fee') !== ($category !== null)) {
            throw new DomainException('حدد نوع الفارق ومبلغه وعملته وسببه، وتصنيف المصروف عند اعتماد الأجر.');
        }
        $original = $this->conversion->amount($amount);
        $normalized = $denomination === null ? $original : $this->conversion->normalizeSyp($original, $denomination);
        if (bccomp($normalized, '0', 4) <= 0) {
            throw new DomainException('يجب أن يكون مبلغ التعديل موجباً.');
        }

        return DB::transaction(function () use ($batch, $actor, $kind, $original, $normalized, $currency, $denomination, $reason, $key, $category): CourierFinancialAdjustment {
            $existing = CourierFinancialAdjustment::query()->where('request_key', $key)->lockForUpdate()->first();
            if ($existing !== null) {
                if ($existing->delivery_batch_id !== $batch->id || $existing->kind !== $kind || $existing->currency_code !== $currency
                    || $existing->syp_denomination !== $denomination?->value || bccomp((string) $existing->amount, $original, 4) !== 0
                    || $existing->reason !== trim($reason) || $existing->expense_category_id !== $category?->id) {
                    throw new DomainException('مفتاح التعديل مستخدم لبيانات مختلفة.');
                }

                return $existing;
            }
            $locked = DeliveryBatch::query()->with('courier')->lockForUpdate()->findOrFail($batch->id);
            if ($locked->status !== 'dispatched' || ! $locked->courier->treasuryAccounts()->wherePivot('currency_code', $currency)->exists()
                || ($category !== null && ! $category->is_active)) {
                throw new DomainException('الدفعة أو حساب عهدة العملة أو تصنيف المصروف غير صالح.');
            }
            $adjustment = CourierFinancialAdjustment::query()->create([
                'delivery_batch_id' => $locked->id, 'courier_id' => $locked->courier_id, 'kind' => $kind,
                'currency_code' => $currency, 'syp_denomination' => $denomination?->value,
                'amount' => $original, 'normalized_amount' => $normalized, 'request_key' => $key,
                'reason' => trim($reason), 'expense_category_id' => $category?->id, 'reported_by' => $actor->id,
            ]);
            $this->audit->record('delivery.financial_adjustment_recorded', $adjustment, $actor,
                newValues: ['kind' => $kind, 'amount' => $original, 'currency' => $currency], request: request());

            return $adjustment;
        }, attempts: 3);
    }

    public function reviewFinancialAdjustment(CourierFinancialAdjustment $adjustment, User $actor, string $decision, string $notes): CourierFinancialAdjustment
    {
        $this->authorize($actor, 'delivery.settle');
        if (! in_array($decision, ['approve_fee', 'review_discrepancy', 'reject'], true) || mb_strlen(trim($notes)) < 10) {
            throw new DomainException('يلزم قرار مراجعة واضح مع سبب من عشرة أحرف على الأقل.');
        }

        return DB::transaction(function () use ($adjustment, $actor, $decision, $notes): CourierFinancialAdjustment {
            $locked = CourierFinancialAdjustment::query()->lockForUpdate()->findOrFail($adjustment->id);
            $status = match ($decision) {
                'approve_fee' => 'approved', 'review_discrepancy' => 'reviewed_unresolved', default => 'rejected',
            };
            if ($locked->status === $status && $locked->review_notes === trim($notes)) {
                return $locked;
            }
            if ($locked->status !== 'pending' || ($decision === 'approve_fee' && $locked->kind !== 'fee')
                || ($decision === 'review_discrepancy' && $locked->kind === 'fee')) {
                throw new DomainException('قرار المراجعة لا يطابق نوع التعديل أو سبق حسمه.');
            }
            if ($decision === 'approve_fee') {
                if (! $actor->can('expenses.manage') || ! $actor->can('accounting.treasury.manage')) {
                    throw new DomainException('اعتماد أجر المندوب يتطلب صلاحيات المصروفات والخزينة.');
                }
                $batch = DeliveryBatch::query()->with('courier')->lockForUpdate()->findOrFail($locked->delivery_batch_id);
                $source = $batch->courier->treasuryAccounts()->wherePivot('currency_code', $locked->currency_code)->firstOrFail();
                $collected = $this->confirmedCollections($batch, $source, $locked->syp_denomination ? SypDenomination::from($locked->syp_denomination) : null);
                $settled = $batch->settlements()->where('currency_code', $locked->currency_code)->where('syp_denomination', $locked->syp_denomination)->sum('normalized_amount');
                $fees = CourierFinancialAdjustment::query()->where('delivery_batch_id', $batch->id)->where('kind', 'fee')->where('status', 'approved')
                    ->where('currency_code', $locked->currency_code)->where('syp_denomination', $locked->syp_denomination)->sum('normalized_amount');
                if (bccomp((string) $locked->normalized_amount, bcsub(bcsub($collected, (string) $settled, 4), (string) $fees, 4), 4) > 0) {
                    throw new DomainException('الأجر يتجاوز التحصيل المؤكد غير المسوى لهذه الدفعة.');
                }
                $expense = $this->expenseDrafts->create([
                    'category_id' => $locked->expense_category_id, 'expense_date' => now()->toDateString(),
                    'currency' => $locked->currency_code, 'amount' => (string) $locked->amount,
                    'payment_method' => PaymentMethod::Cash, 'syp_denomination' => $locked->syp_denomination ? SypDenomination::from($locked->syp_denomination) : null,
                    'description' => 'أجر مندوب لدفعة '.$batch->batch_number, 'notes' => $locked->reason, 'supplier_id' => null,
                ], [], $actor, Uuid::uuid5(Uuid::NAMESPACE_DNS, 'courier-fee-draft:'.$locked->id)->toString());
                $expense = $this->expensePosting->postCourierFee($expense, $source, $locked, $actor);
                if ($expense->status !== DocumentStatus::Posted) {
                    throw new DomainException('لم يُرحّل أجر المندوب؛ لم يُعتمد الخصم.');
                }
                $locked->expense_id = $expense->id;
            }
            $locked->status = $status;
            $locked->review_notes = trim($notes);
            $locked->reviewed_by = $actor->id;
            $locked->reviewed_at = now();
            $locked->save();
            $this->audit->record('delivery.financial_adjustment_reviewed', $locked, $actor,
                newValues: ['decision' => $decision, 'status' => $status, 'expense_id' => $locked->expense_id], request: request());

            return $locked->refresh();
        }, attempts: 3);
    }

    public function settle(DeliveryBatch $batch, TreasuryAccount $destination, string $amount, User $actor, string $key, string $reference, ?SypDenomination $denomination = null): CourierSettlement
    {
        $this->authorize($actor, 'delivery.settle');
        if (! Str::isUuid($key) || mb_strlen(trim($reference)) < 4) {
            throw new DomainException('يلزم مرجع تسوية ومفتاح عملية صالحان.');
        }

        return DB::transaction(function () use ($batch, $destination, $amount, $actor, $key, $reference, $denomination): CourierSettlement {
            $existing = CourierSettlement::query()->where('idempotency_key', $key)->first();
            if ($existing) {
                if ($existing->delivery_batch_id !== $batch->id || $existing->destination_treasury_account_id !== $destination->id || bccomp((string) $existing->amount, $amount, 4) !== 0
                    || $existing->syp_denomination !== $denomination?->value) {
                    throw new DomainException('مفتاح التسوية مستخدم لعملية مختلفة.');
                }

                return $existing;
            }
            $locked = DeliveryBatch::query()->with('courier')->lockForUpdate()->findOrFail($batch->id);
            $target = TreasuryAccount::query()->lockForUpdate()->findOrFail($destination->id);
            if ($locked->status !== 'dispatched' || ! $target->is_active || $target->type === TreasuryAccountType::Courier || $target->fund_ownership !== FundOwnership::Platform) {
                throw new DomainException('دفعة التوصيل أو الخزينة المستقبلة غير صالحة للتسوية.');
            }
            if (($target->currency_code === 'SYP') !== ($denomination !== null)) {
                throw new DomainException('حدد فئة الليرة السورية للتسوية، ولا تحددها لعملات أخرى.');
            }
            $original = $this->conversion->amount($amount);
            $normalized = $denomination === null ? $original : $this->conversion->normalizeSyp($original, $denomination);
            if (bccomp($normalized, '0', 4) <= 0) {
                throw new DomainException('يجب أن يكون مبلغ التسوية موجباً.');
            }
            $source = $locked->courier->treasuryAccounts()->wherePivot('currency_code', $target->currency_code)->first();
            if (! $source) {
                throw new DomainException('لا توجد عهدة للمندوب بهذه العملة.');
            }
            $collected = $this->confirmedCollections($locked, $source, $denomination);
            $settled = $locked->settlements()->where('currency_code', $target->currency_code)->where('syp_denomination', $denomination?->value)->sum('normalized_amount');
            $approvedFees = CourierFinancialAdjustment::query()->where('delivery_batch_id', $locked->id)->where('kind', 'fee')->where('status', 'approved')
                ->where('currency_code', $target->currency_code)->where('syp_denomination', $denomination?->value)->sum('normalized_amount');
            if (bccomp($normalized, bcsub(bcsub($collected, (string) $settled, 4), (string) $approvedFees, 4), 4) > 0) {
                throw new DomainException('مبلغ التسوية يتجاوز التحصيل المؤكد غير المسوى لهذه الدفعة.');
            }
            $movements = $this->treasury->transfer($source, $target, $normalized, now()->toDateString(), $actor, $key, 'تسوية عهدة دفعة '.$locked->batch_number.' — '.$reference);
            $settlement = CourierSettlement::query()->create([
                'courier_id' => $locked->courier_id, 'delivery_batch_id' => $locked->id,
                'source_treasury_account_id' => $source->id, 'destination_treasury_account_id' => $target->id,
                'treasury_movement_id' => $movements['out']->id, 'currency_code' => $target->currency_code,
                'syp_denomination' => $denomination?->value,
                'amount' => $original, 'normalized_amount' => $normalized,
                'idempotency_key' => $key, 'approved_by' => $actor->id, 'reference' => trim($reference),
            ]);
            $this->audit->record('delivery.custody_settled', $settlement, $actor, newValues: ['amount' => $normalized, 'currency' => $target->currency_code], request: request());

            return $settlement;
        }, attempts: 3);
    }

    private function confirmedCollections(DeliveryBatch $batch, TreasuryAccount $source, ?SypDenomination $denomination): string
    {
        $amount = DB::table('delivery_assignments as assignments')
            ->join('sales_invoices as invoices', 'invoices.order_id', '=', 'assignments.order_id')
            ->join('payments', function ($join): void {
                $join->on('payments.payable_id', '=', 'invoices.id')->where('payments.payable_type', '=', (new SalesInvoice)->getMorphClass());
            })
            ->join('settlement_payments as settlements', 'settlements.id', '=', 'payments.settlement_payment_id')
            ->where('assignments.delivery_batch_id', $batch->id)->where('assignments.status', 'confirmed')
            ->where('payments.method', PaymentMethod::CashOnDelivery->value)
            ->where('settlements.treasury_account_id', $source->id)
            ->where('settlements.syp_denomination', $denomination?->value)
            ->sum('settlements.normalized_amount');

        return bcadd((string) $amount, '0', 4);
    }

    private function assertDispatchable(Order $order): void
    {
        $order->loadMissing(['items.variant.product', 'warehouse']);
        if ($order->items->isEmpty()) {
            throw new DomainException('لا يمكن إرسال طلب بلا بنود: '.$order->order_number);
        }
        $this->fulfillment->assertReadyForDispatch($order);
        foreach ($order->items as $item) {
            $variant = $item->variant;
            if ($variant?->product?->fulfillment_mode === FulfillmentMode::SupplierSourced || ! $variant?->track_inventory || ! $variant?->product?->track_inventory) {
                continue;
            }
            if (! $order->warehouse || ! InventoryLevel::query()->where('warehouse_id', $order->warehouse->id)->where('product_variant_id', $variant->id)->where('reserved_quantity', '>=', $item->quantity)->exists()) {
                throw new DomainException('حجز المخزون غير مكتمل للطلب '.$order->order_number);
            }
        }
    }

    private function assertAggregateReservations(Collection $orders): void
    {
        $required = [];
        foreach ($orders as $order) {
            $order->loadMissing(['items.variant.product', 'warehouse']);
            foreach ($order->items as $item) {
                $variant = $item->variant;
                if ($variant?->product?->fulfillment_mode === FulfillmentMode::SupplierSourced || ! $variant?->track_inventory || ! $variant?->product?->track_inventory) {
                    continue;
                }
                if ($order->source_warehouse_id === null) {
                    throw new DomainException('لا يوجد مستودع مصدر للطلب '.$order->order_number);
                }
                $key = $order->source_warehouse_id.':'.$variant->id;
                $required[$key] = bcadd($required[$key] ?? '0', (string) $item->quantity, 4);
            }
        }
        foreach ($required as $key => $quantity) {
            [$warehouseId, $variantId] = array_map('intval', explode(':', $key));
            $level = InventoryLevel::query()->where('warehouse_id', $warehouseId)->where('product_variant_id', $variantId)->lockForUpdate()->first();
            if ($level === null || bccomp((string) $level->reserved_quantity, $quantity, 4) < 0) {
                throw new DomainException('إجمالي حجوزات الصنف غير كافٍ للطلبات المحددة؛ راجع المخزون قبل التجهيز.');
            }
        }
    }

    /** @param list<int> $orderIds @return list<int> */
    private function ids(array $orderIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $orderIds)));
        if ($ids === [] || count($ids) > 100 || min($ids) < 1) {
            throw new DomainException('اختر بين طلب واحد ومئة طلب.');
        }

        return $ids;
    }

    private function authorize(User $actor, string $permission): void
    {
        if (! $actor->can($permission)) {
            throw new DomainException('ليس لديك صلاحية تنفيذ هذا الإجراء.');
        }
    }
}
