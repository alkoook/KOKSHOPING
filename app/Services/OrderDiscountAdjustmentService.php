<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OrderDiscountAdjustmentService
{
    public function __construct(private AuditService $audit, private PromotionPricingService $pricing) {}

    public function adjust(Order $order, User $actor, string $type, string $value, string $reason, string $requestKey): Order
    {
        abort_unless($actor->can('orders.update') && $actor->can('sales.create'), 403);
        if (! Str::isUuid($requestKey) || mb_strlen(trim($reason)) < 5 || mb_strlen($reason) > 500) {
            throw new DomainException('أدخل سبب التعديل ومفتاح طلب صالحاً قبل حفظ الخصم.');
        }

        return DB::transaction(function () use ($order, $actor, $type, $value, $reason, $requestKey): Order {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            if (AuditLog::query()->where('event', 'order.discount_adjusted')
                ->where('subject_type', $locked->getMorphClass())->where('subject_id', $locked->id)
                ->where('context->request_key', $requestKey)->exists()) {
                return $locked->load('items');
            }
            if (! in_array($locked->status, [OrderStatus::Pending, OrderStatus::Confirmed, OrderStatus::Processing], true)
                || $locked->payment_status !== PaymentStatus::Unpaid
                || $locked->salesInvoice()->exists() || $locked->payments()->exists() || $locked->paymentAttempts()->exists()) {
                throw new DomainException('لا يمكن تعديل خصم طلب أُرسل أو فُوتر أو سُجلت له دفعة. استخدم مسار التصحيح المالي المعتمد.');
            }

            $items = $locked->items()->orderBy('id')->lockForUpdate()->get();
            if ($items->isEmpty() || $items->contains(fn ($item): bool => $item->bundle_id !== null)) {
                throw new DomainException('لا يمكن تعديل خصم باقة ذات سعر مستقل أو طلب بلا منتجات.');
            }
            $baseTotal = '0.0000';
            $grossTotal = '0.0000';
            $currentLineTotal = '0.0000';
            $bases = [];
            foreach ($items as $item) {
                if ($item->original_unit_price === null || bccomp((string) $item->quantity, '0', 4) <= 0) {
                    throw new DomainException('سعر أو كمية أحد بنود الطلب التاريخية غير مكتملين. راجع الطلب قبل تعديله.');
                }
                $gross = bcmul((string) $item->original_unit_price, (string) $item->quantity, 4);
                $grossTotal = bcadd($grossTotal, $gross, 4);
                $currentLineTotal = bcadd($currentLineTotal, (string) $item->line_total, 4);
                $base = bcsub($gross, (string) ($item->automatic_discount_total ?? '0'), 4);
                if (bccomp($base, '0', 4) < 0) {
                    throw new DomainException('قيم خصم المنتجات التاريخية غير متسقة. راجع الطلب قبل تعديله.');
                }
                $bases[$item->id] = $base;
                $baseTotal = bcadd($baseTotal, $base, 4);
            }
            if (bccomp($grossTotal, (string) $locked->subtotal, 4) !== 0
                || bccomp(bcadd(bcadd($currentLineTotal, (string) $locked->tax_total, 4), (string) $locked->shipping_total, 4), (string) $locked->grand_total, 4) !== 0) {
                throw new DomainException('إجماليات الطلب التاريخية غير متطابقة؛ راجع الطلب قبل تعديل الخصم.');
            }
            if (bccomp($baseTotal, '0', 4) <= 0) {
                throw new DomainException('لا يوجد مبلغ متبقٍ قابل للخصم في هذا الطلب.');
            }
            $discount = $this->pricing->manualDiscountAmount($type, $value, $baseTotal);
            if ($discount === null) {
                throw new DomainException('قيمة الخصم غير صالحة أو تتجاوز قيمة المنتجات بعد العروض.');
            }

            $before = ['grand_total' => $locked->grand_total, 'discount_total' => $locked->discount_total,
                'manual_discount_reason' => $locked->manual_discount_reason,
                'items' => $items->map(fn ($item): array => ['id' => $item->id, 'line_total' => $item->line_total,
                    'discount_total' => $item->discount_total, 'manual_discount_total' => $item->manual_discount_total,
                    'effective_unit_price' => $item->effective_unit_price])->all()];
            $remaining = $discount;
            $lineTotals = '0.0000';
            foreach ($items as $index => $item) {
                $share = $index === $items->count() - 1 ? $remaining : bcdiv(bcmul($discount, $bases[$item->id], 8), $baseTotal, 4);
                if (bccomp($share, $bases[$item->id], 4) > 0) {
                    throw new DomainException('تعذر توزيع الخصم على بنود الطلب دون تجاوز سعر أحدها.');
                }
                $remaining = bcsub($remaining, $share, 4);
                $lineTotal = bcsub($bases[$item->id], $share, 4);
                $item->update([
                    'manual_discount_total' => $share,
                    'discount_total' => bcadd((string) ($item->automatic_discount_total ?? '0'), $share, 4),
                    'line_total' => $lineTotal,
                    'effective_unit_price' => bcdiv($lineTotal, (string) $item->quantity, 4),
                ]);
                $lineTotals = bcadd($lineTotals, $lineTotal, 4);
            }
            $totalDiscount = bcsub((string) $locked->subtotal, $lineTotals, 4);
            $grandTotal = bcadd(bcadd($lineTotals, (string) $locked->tax_total, 4), (string) $locked->shipping_total, 4);
            $locked->update(['discount_total' => $totalDiscount, 'grand_total' => $grandTotal,
                'manual_discount_reason' => trim($reason), 'manual_discount_by' => $actor->id]);
            $locked->load('items');
            $this->audit->record('order.discount_adjusted', $locked, $actor, oldValues: $before,
                newValues: ['grand_total' => $grandTotal, 'discount_total' => $totalDiscount,
                    'manual_discount_reason' => trim($reason), 'items' => $locked->items->map(fn ($item): array => [
                        'id' => $item->id, 'line_total' => $item->line_total, 'discount_total' => $item->discount_total,
                        'manual_discount_total' => $item->manual_discount_total,
                        'effective_unit_price' => $item->effective_unit_price])->all()],
                context: ['request_key' => $requestKey, 'type' => $type, 'value' => $value], request: request());

            return $locked;
        }, attempts: 3);
    }
}
