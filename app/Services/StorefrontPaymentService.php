<?php

namespace App\Services;

use App\Enums\AccountType;
use App\Enums\ControlAccountPurpose;
use App\Enums\FundOwnership;
use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\SypDenomination;
use App\Models\Account;
use App\Models\AccountingControlAccount;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Models\SalesInvoice;
use App\Models\TreasuryAccount;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

class StorefrontPaymentService
{
    public function __construct(
        private DocumentNumberService $numbers,
        private AuditService $audit,
        private PaymentService $payments,
        private StorefrontSettings $settings,
        private AdminNotificationService $notifications,
    ) {}

    public function createPendingShamCash(Order $order, string $reference, string $idempotencyKey): PaymentAttempt
    {
        return PaymentAttempt::query()->firstOrCreate(
            ['idempotency_key' => $idempotencyKey],
            [
                'order_id' => $order->id,
                'method' => PaymentMethod::ShamCash,
                'status' => PaymentAttemptStatus::PendingVerification,
                'currency' => $order->currency,
                'amount' => $order->grand_total,
                'reference' => $reference,
            ],
        );
    }

    public function verify(PaymentAttempt $attempt, User $actor): Payment
    {
        return DB::transaction(function () use ($attempt, $actor): Payment {
            $lockedAttempt = PaymentAttempt::query()->with('order.customer')->lockForUpdate()->findOrFail($attempt->id);
            $payment = Payment::query()->with('settlementPayment')->where('idempotency_key', $lockedAttempt->idempotency_key)->lockForUpdate()->first();

            if ($payment !== null) {
                if ($lockedAttempt->status !== PaymentAttemptStatus::Verified || $payment->settlement_payment_id === null) {
                    throw new DomainException('تعذر إعادة اعتماد دفعة ShamCash غير مكتملة محاسبيًا؛ راجع السجل المالي قبل المحاولة مجددًا.');
                }

                return $payment;
            }

            if ($lockedAttempt->status !== PaymentAttemptStatus::PendingVerification) {
                throw new DomainException('Only pending payment attempts can be verified.');
            }

            $order = Order::query()->with('customer')->lockForUpdate()->findOrFail($lockedAttempt->order_id);

            if ($order->customer === null) {
                throw new DomainException('لا يمكن اعتماد دفعة ShamCash: لا يوجد عميل مرتبط بالطلب.');
            }

            $treasuryAccount = $this->shamCashTreasuryAccount($lockedAttempt->currency);
            $this->assertCustomerAdvancesAccount();
            $invoice = SalesInvoice::query()->where('order_id', $order->id)->lockForUpdate()->first();
            $paidAt = now()->toDateTimeString();
            $denomination = strtoupper($lockedAttempt->currency) === 'SYP' ? SypDenomination::New : null;

            $payment = $invoice?->status->value === 'posted'
                ? $this->payments->registerInvoicePayment(
                    $invoice,
                    $treasuryAccount,
                    $lockedAttempt->amount,
                    $lockedAttempt->method,
                    $actor,
                    $paidAt,
                    $lockedAttempt->idempotency_key,
                    $denomination,
                    $lockedAttempt->reference,
                    'ShamCash storefront payment for order '.$order->order_number,
                )
                : $this->payments->recordAdvance(
                    $order->customer,
                    $treasuryAccount,
                    $lockedAttempt->amount,
                    $lockedAttempt->method,
                    $actor,
                    $paidAt,
                    $lockedAttempt->idempotency_key,
                    $denomination,
                    $lockedAttempt->reference,
                    'ShamCash storefront advance for order '.$order->order_number,
                );

            $lockedAttempt->update([
                'status' => PaymentAttemptStatus::Verified,
                'verified_by' => $actor->id,
                'verified_at' => now(),
            ]);
            $order->update(['payment_status' => PaymentStatus::Paid]);
            $this->audit->record('storefront.payment_verified', $payment, $actor, newValues: [
                'order_id' => $order->id,
                'amount' => $payment->amount,
                'method' => $payment->method->value,
                'reference' => $payment->reference,
            ], request: request());

            $this->notifications->publish("payment.verified:{$lockedAttempt->id}", 'general', 'تأكيد دفعة', "تم تأكيد دفعة الطلب {$order->order_number}", 'admin.orders.show', $order->id, 'payment');

            return $payment;
        }, attempts: 3);
    }

    private function shamCashTreasuryAccount(string $currency): TreasuryAccount
    {
        $currency = strtoupper($currency);
        $settingKey = match ($currency) {
            'USD' => 'storefront.sham_cash_treasury_account_id_usd',
            'SYP' => 'storefront.sham_cash_treasury_account_id_syp',
            default => throw new DomainException("لا توجد خزينة ShamCash مهيأة للعملة {$currency}."),
        };
        $accountId = $this->settings->getManaged($settingKey);

        if (! is_numeric($accountId)) {
            throw new DomainException("إعداد خزينة ShamCash لعملة {$currency} مفقود. اختر خزينة نشطة من إعدادات المتجر.");
        }

        $account = TreasuryAccount::query()->with('ledgerAccount.children')->find((int) $accountId);

        if ($account === null
            || ! $account->is_active
            || $account->fund_ownership !== FundOwnership::Platform
            || $account->currency_code !== $currency
            || $account->ledgerAccount === null
            || ! $account->ledgerAccount->is_active
            || ! $account->ledgerAccount->is_control_account
            || $account->ledgerAccount->children->isNotEmpty()) {
            throw new DomainException("إعداد خزينة ShamCash لعملة {$currency} غير صالح؛ راجع الخزينة وحساب الأستاذ العام المرتبط بها.");
        }

        return $account;
    }

    private function assertCustomerAdvancesAccount(): void
    {
        $accountId = $this->settings->getManaged('storefront.customer_advances_account_id');

        if (! is_numeric($accountId)) {
            throw new DomainException('إعداد حساب Customer Advances مفقود. اختر حساب الالتزامات الرقابي من إعدادات المتجر.');
        }

        $account = Account::query()->with('children')->find((int) $accountId);
        $mapping = AccountingControlAccount::query()
            ->where('purpose', ControlAccountPurpose::CustomerAdvances->value)
            ->first();

        if ($account === null
            || ! $account->is_active
            || $account->type !== AccountType::Liability
            || ! $account->is_control_account
            || $account->allows_posting
            || $account->children->isNotEmpty()
            || $mapping === null
            || $mapping->account_id !== $account->id) {
            throw new DomainException('إعداد حساب Customer Advances غير صالح أو لا يطابق تعيين حساب التحكم المحاسبي.');
        }
    }

    public function reject(PaymentAttempt $attempt, User $actor, string $reason): PaymentAttempt
    {
        return DB::transaction(function () use ($attempt, $actor, $reason): PaymentAttempt {
            $lockedAttempt = PaymentAttempt::query()->lockForUpdate()->findOrFail($attempt->id);

            if ($lockedAttempt->status === PaymentAttemptStatus::Rejected) {
                return $lockedAttempt;
            }

            if ($lockedAttempt->status !== PaymentAttemptStatus::PendingVerification) {
                throw new DomainException('Only pending payment attempts can be rejected.');
            }

            $lockedAttempt->update([
                'status' => PaymentAttemptStatus::Rejected,
                'verified_by' => $actor->id,
                'verified_at' => now(),
                'rejection_reason' => $reason,
            ]);
            $lockedAttempt->order()->update(['payment_status' => PaymentStatus::Unpaid]);
            $this->audit->record('storefront.payment_rejected', $lockedAttempt, $actor, newValues: [
                'order_id' => $lockedAttempt->order_id,
                'reason' => $reason,
            ], request: request());

            $this->notifications->publish("payment.rejected:{$lockedAttempt->id}", 'general', 'رفض دفعة', "تم رفض مرجع دفع الطلب {$lockedAttempt->order->order_number}", 'admin.orders.show', $lockedAttempt->order_id, 'payment');

            return $lockedAttempt->refresh();
        }, attempts: 3);
    }
}
