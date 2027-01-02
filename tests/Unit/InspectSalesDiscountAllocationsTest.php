<?php

use App\Models\SalesInvoiceDiscount;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
    DB::purge('sqlite');
    expect(config('database.default'))->toBe('sqlite')
        ->and(DB::connection()->getDatabaseName())->toBe(':memory:');
    config(['kokshoping.installation' => 'branch1']);
    Schema::create('sales_invoice_discounts', function (Blueprint $table): void {
        $table->id();
        $table->string('discount_number');
        $table->unsignedBigInteger('sales_invoice_id');
        $table->decimal('amount', 20, 4);
        $table->string('status');
        $table->unsignedBigInteger('journal_entry_id')->nullable();
    });
    Schema::create('journal_entries', function (Blueprint $table): void {
        $table->id();
        $table->string('status');
        $table->string('source_type');
        $table->unsignedBigInteger('source_id');
        $table->string('posting_type');
    });
    Schema::create('sales_invoice_items', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('sales_invoice_id');
    });
    Schema::create('sales_invoice_discount_allocations', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('sales_invoice_discount_id');
        $table->unsignedBigInteger('sales_invoice_item_id');
        $table->decimal('amount', 20, 4);
    });
    DB::table('journal_entries')->insert(['id' => 1, 'status' => 'posted', 'source_type' => (new SalesInvoiceDiscount)->getMorphClass(), 'source_id' => 1, 'posting_type' => 'sales_invoice.discount_credit_note']);
    DB::table('sales_invoice_discounts')->insert(['id' => 1, 'discount_number' => 'SD-TEST-1', 'sales_invoice_id' => 7, 'amount' => '200.0000', 'status' => 'posted', 'journal_entry_id' => 1]);
    DB::table('sales_invoice_items')->insert(['id' => 1, 'sales_invoice_id' => 7]);
});

it('reports complete allocations without changing financial records', function (): void {
    DB::table('sales_invoice_discount_allocations')->insert(['sales_invoice_discount_id' => 1, 'sales_invoice_item_id' => 1, 'amount' => '200.0000']);
    $before = DB::table('sales_invoice_discounts')->get()->toJson();
    $allocations = DB::table('sales_invoice_discount_allocations')->get()->toJson();

    $this->artisan('accounting:inspect-discount-allocations')
        ->expectsOutputToContain('الحالات التي تحتاج مراجعة: 0')
        ->assertSuccessful();

    expect(DB::table('sales_invoice_discounts')->get()->toJson())->toBe($before)
        ->and(DB::table('sales_invoice_discount_allocations')->get()->toJson())->toBe($allocations);
});

it('reports a historical discount without an allocation and leaves it unchanged', function (): void {
    $this->artisan('accounting:inspect-discount-allocations')
        ->expectsOutputToContain('SD-TEST-1')
        ->expectsOutputToContain('التوزيع غير موجود')
        ->assertFailed();

    expect(DB::table('sales_invoice_discount_allocations')->count())->toBe(0);
});

it('reports allocations attached to another invoice or with an incorrect total', function (int $invoiceId, string $amount): void {
    DB::table('sales_invoice_items')->where('id', 1)->update(['sales_invoice_id' => $invoiceId]);
    DB::table('sales_invoice_discount_allocations')->insert(['sales_invoice_discount_id' => 1, 'sales_invoice_item_id' => 1, 'amount' => $amount]);

    $this->artisan('accounting:inspect-discount-allocations')
        ->expectsOutputToContain('التوزيع غير مطابق')
        ->assertFailed();
})->with([[8, '200.0000'], [7, '199.9999']]);

it('reports an incorrectly linked journal entry', function (): void {
    DB::table('sales_invoice_discount_allocations')->insert(['sales_invoice_discount_id' => 1, 'sales_invoice_item_id' => 1, 'amount' => '200.0000']);
    DB::table('journal_entries')->where('id', 1)->update(['source_id' => 2]);

    $this->artisan('accounting:inspect-discount-allocations')
        ->expectsOutputToContain('قيد الخصم غير مطابق')
        ->assertFailed();
});

it('refuses to inspect a master installation', function (): void {
    config(['kokshoping.installation' => 'master']);

    $this->artisan('accounting:inspect-discount-allocations')->assertFailed();
});
