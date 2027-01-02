<?php

use App\Services\ReportCenterService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

uses(TestCase::class);

it('refuses profitability when an allocation belongs to another invoice', function (string $sourceDate, string $itemDate, ?string $postedAt): void {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
    DB::purge('sqlite');
    expect(config('database.default'))->toBe('sqlite')->and(DB::connection()->getDatabaseName())->toBe(':memory:');
    Schema::create('accounting_configurations', function (Blueprint $table): void {
        $table->id();
        $table->integer('singleton_key');
        $table->string('functional_currency_code');
    });
    Schema::create('accounting_account_mappings', function (Blueprint $table): void {
        $table->id();
        $table->string('purpose');
    });
    Schema::create('sales_invoices', function (Blueprint $table): void {
        $table->id();
        $table->string('status');
        $table->string('currency');
        $table->date('invoice_date');
        $table->string('syp_denomination')->nullable();
    });
    Schema::create('sales_invoice_items', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('sales_invoice_id');
        $table->unsignedBigInteger('product_variant_id');
        $table->string('product_name');
        $table->string('sku');
        $table->decimal('quantity');
        $table->decimal('line_total');
        $table->decimal('discount_total');
        $table->decimal('line_cost');
    });
    Schema::create('sales_invoice_discounts', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('sales_invoice_id');
        $table->decimal('amount');
        $table->string('status');
        $table->timestamp('posted_at')->nullable();
    });
    Schema::create('sales_invoice_discount_allocations', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('sales_invoice_discount_id');
        $table->unsignedBigInteger('sales_invoice_item_id');
        $table->decimal('amount');
    });
    Schema::create('sales_returns', function (Blueprint $table): void {
        $table->id();
        $table->string('status');
        $table->date('return_date');
    });
    Schema::create('sales_return_items', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('sales_return_id');
        $table->unsignedBigInteger('sales_invoice_item_id');
        $table->decimal('line_total');
        $table->decimal('line_cost');
    });
    DB::table('accounting_configurations')->insert(['singleton_key' => 1, 'functional_currency_code' => 'USD']);
    DB::table('accounting_account_mappings')->insert(['purpose' => 'cost_of_goods_sold']);
    DB::table('sales_invoices')->insert([
        ['id' => 1, 'status' => 'posted', 'currency' => 'USD', 'invoice_date' => $sourceDate],
        ['id' => 2, 'status' => 'posted', 'currency' => 'USD', 'invoice_date' => $itemDate],
    ]);
    DB::table('sales_invoice_items')->insert([
        ['id' => 1, 'sales_invoice_id' => 1, 'product_variant_id' => 1, 'product_name' => 'A', 'sku' => 'A', 'quantity' => 1, 'line_total' => 1000, 'discount_total' => 0, 'line_cost' => 500],
        ['id' => 2, 'sales_invoice_id' => 2, 'product_variant_id' => 2, 'product_name' => 'B', 'sku' => 'B', 'quantity' => 1, 'line_total' => 1000, 'discount_total' => 0, 'line_cost' => 500],
    ]);
    DB::table('sales_invoice_discounts')->insert(['id' => 1, 'sales_invoice_id' => 1, 'amount' => 200, 'status' => 'posted', 'posted_at' => $postedAt]);
    DB::table('sales_invoice_discount_allocations')->insert([
        ['sales_invoice_discount_id' => 1, 'sales_invoice_item_id' => 1, 'amount' => 200],
        ['sales_invoice_discount_id' => 1, 'sales_invoice_item_id' => 2, 'amount' => 50],
    ]);

    $report = app(ReportCenterService::class)->report('product-profitability', '2026-12-30', '2026-12-30', 'USD');
    expect($report['warning'])->not->toBeNull()->and($report['rows']->count())->toBe(0);
    expect(fn () => app(ReportCenterService::class)->exportSource('product-profitability', '2026-12-30', '2026-12-30', 'USD'))->toThrow(DomainException::class);
})->with([
    'both invoices in period' => ['2026-12-30', '2026-12-30', '2026-12-30 12:00:00'],
    'source outside period' => ['2026-12-29', '2026-12-30', '2026-12-30 12:00:00'],
    'item outside period' => ['2026-12-30', '2026-12-29', '2026-12-30 12:00:00'],
    'source outside period with missing posting timestamp' => ['2026-12-29', '2026-12-30', null],
]);
