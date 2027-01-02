<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Enums\FundOwnership;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\SettlementDirection;
use App\Enums\SypDenomination;
use App\Enums\TreasuryAccountType;
use App\Models\DeliveryCompanyCollection;
use App\Models\OpenItem;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Models\SalesInvoice;
use App\Models\SettlementPayment;
use App\Models\ShippingMethod;
use App\Models\TreasuryAccount;
use App\Models\User;
use DomainException;
use Ramsey\Uuid\Uuid;

class OrderDeliveryCollectionService
{
    public function __construct(
        private PaymentService $payments,
        private DeliveryCompanyReceivableService $companies,
        private StorefrontAdvanceApplicationService $advances,
        private StorefrontSettings $settings,
        private AuditService $audit,
    ) {}

    public function collect(Order $order, SalesInvoice $invoice, User $actor): void
    {
        if ($invoice->status !== DocumentStatus::Posted || $invoice->order_id !== $order->id || $invoice->returns()->exists()) {
            throw new DomainException('لا يمكن تحصيل طلب بفاتورة غير معتمدة أو لها مرتجع؛ راجع تسوية الطلب.');
        }

        $this->advances->assertSafeOrderLink($invoice);
        $this->applyAdvances($invoice, $actor);
        $invoice->refresh();
        $item = $this->payments->assertInvoiceBalance($invoice);
        $outstanding = (string) $item->outstanding_amount;
        if (bccomp($outstanding, '0', 4) < 0) {
            throw new DomainException('رصيد الطلب غير متطابق؛ راجع التسوية قبل التسليم.');
        }

        $assignment = $order->deliveryAssignment()->with('courier.treasuryAccounts')->lockForUpdate()->first();
        if ($assignment?->reported_amount !== null) {
            $reported = $order->currency === 'SYP' && $assignment->reported_denomination === 'old'
                ? bcdiv((string) $assignment->reported_amount, CurrencyConversionService::SYP_OLD_TO_NEW_RATIO, 4)
                : (string) $assignment->reported_amount;
            if (bccomp($reported, $outstanding, 4) !== 0) {
                throw new DomainException('المبلغ الذي أبلغ به المندوب لا يطابق المتبقي؛ راجع التحصيل قبل اعتماد التسليم.');
            }
        }

        if (bccomp($outstanding, '0', 4) > 0) {
            $denomination = $invoice->currency === 'SYP' ? SypDenomination::New : null;
            $company = $order->shipping_method_id === null ? null : ShippingMethod::query()
                ->whereKey($order->shipping_method_id)->value('delivery_company_id');

            if ($order->payment_method === PaymentMethod::CashOnDelivery && $company !== null) {
                $this->companies->collect($order, $outstanding, $denomination, $actor,
                    Uuid::uuid5(Uuid::NAMESPACE_DNS, 'delivery-company-collection:'.$order->id)->toString());
            } else {
                $method = in_array($order->payment_method, [null, PaymentMethod::CashOnDelivery, PaymentMethod::Credit, PaymentMethod::Other], true)
                    ? PaymentMethod::tryFrom((string) $this->settings->getManaged('orders.collection.method', 'cash'))
                    : $order->payment_method;
                if ($method === null || in_array($method, [PaymentMethod::Credit, PaymentMethod::CashOnDelivery, PaymentMethod::Other], true)) {
                    throw new DomainException('اختر طريقة تحصيل فعلية من إعدادات التحصيل التلقائي.');
                }

                if ($order->payment_method === PaymentMethod::CashOnDelivery && $assignment?->courier_id !== null) {
                    if (! $actor->can('delivery.confirm') || ! $assignment->courier?->is_active || $method !== PaymentMethod::Cash) {
                        throw new DomainException('تحصيل المندوب يتطلب صلاحية اعتماد التسليم ومندوباً نشطاً وطريقة تحصيل نقدية.');
                    }
                    $accounts = $assignment->courier->treasuryAccounts->filter(fn (TreasuryAccount $account): bool => $account->currency_code === $invoice->currency);
                    if ($accounts->count() !== 1) {
                        throw new DomainException('حدد عهدة واحدة صحيحة للمندوب بعملة الطلب قبل تأكيد التسليم.');
                    }
                    $account = $accounts->first();
                    $this->assertTreasury($account, $invoice->currency, PaymentMethod::Cash, true);
                } else {
                    $account = $this->treasury($invoice->currency, $method);
                }

                $this->payments->registerInvoicePayment($invoice, $account, $outstanding,
                    $account->type === TreasuryAccountType::Courier ? PaymentMethod::CashOnDelivery : $method, $actor,
                    now()->toDateTimeString(), Uuid::uuid5(Uuid::NAMESPACE_DNS, 'order-delivery-collection:'.$order->id)->toString(),
                    $denomination, null, $account->type === TreasuryAccountType::Courier
                        ? 'تحصيل الطلب محفوظ في عهدة المندوب حتى التحويل الفعلي.' : 'تحصيل المتبقي بتأكيد تسليم الطلب.');
            }
        }

        $this->assertSettled($order, $invoice->refresh());
        $order->update(['payment_status' => PaymentStatus::Paid]);
        $this->audit->record('order.delivery_collected', $order, $actor, newValues: [
            'sales_invoice_id' => $invoice->id, 'collected_remaining' => $outstanding,
            'currency' => $invoice->currency, 'paid_total' => $invoice->paid_total,
            'outstanding' => '0.0000',
        ], request: request());
    }

    public function assertSettled(Order $order, SalesInvoice $invoice): void
    {
        if ($invoice->order_id !== $order->id || $invoice->status !== DocumentStatus::Posted || $invoice->returns()->exists()) {
            throw new DomainException('راجع الفاتورة والمرتجعات قبل إعادة تأكيد تسليم الطلب.');
        }
        $item = $this->payments->assertInvoiceBalance($invoice);
        if (bccomp((string) $item->outstanding_amount, '0', 4) !== 0 || $invoice->payment_status !== PaymentStatus::Paid) {
            throw new DomainException('الطلب المسلّم سابقاً يحتاج مراجعة التحصيل من إجراء التسوية التاريخية.');
        }
    }

    public function treasury(string $currency, PaymentMethod $method): TreasuryAccount
    {
        $key = $method === PaymentMethod::ShamCash
            ? 'storefront.sham_cash_treasury_account_id_'.strtolower($currency)
            : 'orders.collection.treasury_'.strtolower($currency);
        $id = $this->settings->getManaged($key);
        $account = is_numeric($id) ? TreasuryAccount::query()->lockForUpdate()->find((int) $id) : null;
        if ($account === null) {
            throw new DomainException('خزينة التحصيل الافتراضية بعملة '.$currency.' غير مهيأة؛ حددها في إعدادات التحصيل التلقائي.');
        }
        $this->assertTreasury($account, $currency, $method);

        return $account;
    }

    /** @return array{total:string, discount:string, received:string, outstanding:?string, methods:string, collector:string}|null */
    public function summary(Order $order): ?array
    {
        $invoice = $order->salesInvoice;
        if ($invoice === null) {
            return null;
        }
        $item = OpenItem::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->first();
        $company = DeliveryCompanyCollection::query()->with('company')->where('order_id', $order->id)->first();
        $convert = fn (string $amount): string => $invoice->currency === 'SYP' && $invoice->syp_denomination === SypDenomination::Old
            ? bcdiv($amount, CurrencyConversionService::SYP_OLD_TO_NEW_RATIO, 4) : $amount;
        $discount = bcadd((string) $invoice->discount_total, (string) $invoice->discounts()->where('status', DocumentStatus::Posted)->sum('amount'), 4);
        $payments = $invoice->payments;

        return [
            'total' => $convert((string) $invoice->grand_total), 'discount' => $convert($discount),
            'received' => $convert((string) $invoice->paid_total), 'outstanding' => $item?->outstanding_amount,
            'methods' => $payments->map(fn (Payment $payment): string => $payment->method->label())->unique()->implode('، ') ?: 'مقدمات العميل المخصصة',
            'collector' => $company !== null ? 'شركة التوصيل: '.$company->company->name.' — حتى التحويل الفعلي'
                : ($payments->map(fn (Payment $payment): ?string => $payment->settlementPayment?->treasuryAccount?->name)->filter()->unique()->implode('، ') ?: 'مقدمات العميل المخصصة'),
        ];
    }

    private function assertTreasury(TreasuryAccount $account, string $currency, PaymentMethod $method, bool $custody = false): void
    {
        $matches = match ($account->type) {
            TreasuryAccountType::Cashbox => $method === PaymentMethod::Cash,
            TreasuryAccountType::Wallet => in_array($method, [PaymentMethod::Wallet, PaymentMethod::ShamCash], true),
            TreasuryAccountType::Bank => in_array($method, [PaymentMethod::BankTransfer, PaymentMethod::Card], true),
            TreasuryAccountType::Courier => $custody && $method === PaymentMethod::Cash,
            default => false,
        };
        if (! $matches || ! $account->is_active || $account->fund_ownership !== FundOwnership::Platform || $account->currency_code !== $currency) {
            throw new DomainException('خزينة التحصيل غير نشطة أو لا تطابق عملة الطلب وطريقة قبضه؛ صحح الإعدادات.');
        }
    }

    public function applyAdvances(SalesInvoice $invoice, User $actor, ?string $allocatedOn = null): void
    {
        $this->advances->apply($invoice, $actor, $allocatedOn);
        $item = $this->payments->assertInvoiceBalance($invoice->refresh());
        $reservedKeys = PaymentAttempt::query()->where('order_id', '!=', $invoice->order_id)->select('idempotency_key');
        $reservedPayments = Payment::query()->whereIn('idempotency_key', $reservedKeys)->whereNotNull('settlement_payment_id')->select('settlement_payment_id');
        $advances = SettlementPayment::query()->where('party_type', $invoice->customer->getMorphClass())
            ->where('party_id', $invoice->customer_id)->where('direction', SettlementDirection::Receipt)
            ->where('currency_code', $invoice->currency)->whereIn('status', ['posted', 'partially_applied'])
            ->where('unapplied_amount', '>', 0)->whereNotIn('id', $reservedPayments)->orderBy('id')->lockForUpdate()->get();
        foreach ($advances as $advance) {
            $item->refresh();
            if (bccomp((string) $item->outstanding_amount, '0', 4) <= 0) {
                break;
            }
            $amount = bccomp((string) $advance->unapplied_amount, (string) $item->outstanding_amount, 4) < 0
                ? (string) $advance->unapplied_amount : (string) $item->outstanding_amount;
            $this->payments->allocateAdvance($advance, [[
                'open_item' => $item, 'payment_amount' => $amount, 'document_amount' => $amount,
                'idempotency_key' => Uuid::uuid5(Uuid::NAMESPACE_DNS, "delivery-advance:{$invoice->id}:{$advance->id}")->toString(),
            ]], $allocatedOn ?? today()->toDateString(), $actor);
        }
    }
}
