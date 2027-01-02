<?php

use App\Enums\ControlAccountPurpose;
use App\Enums\PaymentAttemptStatus;
use App\Enums\TreasuryAccountType;
use App\Models\PaymentAttempt;
use App\Models\User;
use App\Services\AccountingControlAccountService;
use App\Services\AuditService;
use App\Services\StorefrontPaymentService;
use App\Services\StorefrontSettings;
use Illuminate\Support\Facades\DB;
use Tests\Support\PaymentIntegrationTestContext;

test('only approved external transfers reserve a case-sensitive provider account reference', function () {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    foreach ([$context['usd_cash'], $context['syp_cash']] as $wallet) {
        $wallet->update(['type' => TreasuryAccountType::Wallet]);
    }
    app(StorefrontSettings::class)->update([
        'storefront.sham_cash_destination' => 'SYNTHETIC-ACCOUNT-1',
        'storefront.sham_cash_treasury_account_id_usd' => (string) $context['usd_cash']->id,
        'storefront.customer_advances_account_id' => (string) app(AccountingControlAccountService::class)->account(ControlAccountPurpose::CustomerAdvances)->id,
    ], app(AuditService::class), $actor);
    $first = PaymentAttempt::factory()->create(['reference' => 'CASE-sensitive-01']);
    $second = PaymentAttempt::factory()->create(['reference' => '  CASE-sensitive-01  ']);
    $service = app(StorefrontPaymentService::class);
    $payment = $service->verify($second, $actor);
    expect($service->verify($second, $actor)->id)->toBe($payment->id);
    expect(fn () => $service->verify($first, $actor))->toThrow(DomainException::class, 'مرجع التحويل');
    expect(PaymentAttempt::findOrFail($first->id)->status)->toBe(PaymentAttemptStatus::PendingVerification);
    expect(DB::table('verified_external_payment_references')->count())->toBe(1);
});
