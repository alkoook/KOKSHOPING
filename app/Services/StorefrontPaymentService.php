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
use Illuminate\Database\UniqueConstraintViolationException;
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
        if (! $actor->is_active || ! $actor->can('accounting.payments.manage')) {
            throw new DomainException('لا تملك صلاحية اعتماد التحويلات المالية.');
        }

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
            $destination = trim((string) $this->settings->get('storefront.sham_cash_destination', ''));
            $reference = self::normalizedReference((string) $lockedAttempt->reference);
            if ($destination === '' || $reference === '' || mb_strlen($reference) > 120) {
                throw new DomainException('حدد حساب استلام ShamCash ومرجع التحويل الصحيح قبل الاعتماد.');
            }
            $scope = self::receivingDestinationScope($destination);
            DB::table('treasury_accounts')->where('id', $treasuryAccount->id)->lockForUpdate()->first();
            if (DB::table('verified_external_payment_references')->where('provider', 'sham_cash')->where('account_scope', $scope)->where('normalized_reference', $reference)->exists()) {
                throw new DomainException('تم اعتماد مرجع التحويل نفسه سابقاً؛ لا يمكن احتساب التحويل مرتين.');
            }
            $legacyDuplicate = PaymentAttempt::query()->where('method', PaymentMethod::ShamCash)->where('status', PaymentAttemptStatus::Verified)
                ->whereKeyNot($lockedAttempt->id)->whereDoesntHave('externalReferenceClaim')
                ->cursor()->contains(fn (PaymentAttempt $previous): bool => self::normalizedReference((string) $previous->reference) === $reference);
            if ($legacyDuplicate) {
                throw new DomainException('يوجد تحويل تاريخي معتمد بهذا المرجع؛ راجعه قبل اعتماد تحويل آخر.');
            }
            try {
                DB::table('verified_external_payment_references')->insert([
                    'provider' => 'sham_cash', 'account_scope' => $scope, 'normalized_reference' => $reference,
                    'payment_attempt_id' => $lockedAttempt->id, 'treasury_account_id' => $treasuryAccount->id, 'created_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException $exception) {
                throw new DomainException('سبق اعتماد التحويل؛ حدّث الصفحة وراجع سجل الدفعات.', previous: $exception);
            }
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

    public static function normalizedReference(string $reference): string
    {
        return preg_replace('/^\s+|\s+$/u', '', $reference) ?? trim($reference);
    }

    public static function receivingDestinationScope(string $destination): string
    {
        return hash('sha256', trim($destination));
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
