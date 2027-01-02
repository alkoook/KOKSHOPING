<?php

namespace Database\Seeders;

use App\Enums\ExchangeRateType;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\ProductStatus;
use App\Enums\ProductType;
use App\Enums\SypDenomination;
use App\Jobs\SendTelegramMessage;
use App\Models\Account;
use App\Models\AccountingConfiguration;
use App\Models\Category;
use App\Models\Customer;
use App\Models\DeliveryCompany;
use App\Models\DeliveryCompanyCollection;
use App\Models\ExchangeRate;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PurchaseInvoice;
use App\Models\SalesInvoice;
use App\Models\ShippingArea;
use App\Models\ShippingMethod;
use App\Models\Supplier;
use App\Models\TreasuryAccount;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\DeliveryCompanyReceivableService;
use App\Services\ExchangeRateService;
use App\Services\InvoiceCreationService;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\PurchaseInvoiceService;
use App\Services\SalesInvoiceService;
use App\Services\StorefrontOrderService;
use App\Services\TelegramService;
use App\Services\TreasuryService;
use Illuminate\Database\Seeder;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Ramsey\Uuid\Uuid;
use RuntimeException;

class QuickDemoSeeder extends Seeder
{
    private const PREFIX = 'KOKILO-QUICK-DEMO-';

    private const TRANSACTION_TABLES = [
        'orders', 'order_items', 'order_status_histories', 'payment_attempts',
        'sales_invoices', 'sales_invoice_items', 'sales_returns', 'sales_return_items',
        'purchase_invoices', 'purchase_invoice_items', 'purchase_returns', 'purchase_return_items',
        'payments', 'settlement_payments', 'payment_allocations', 'open_items',
        'journal_entries', 'journal_entry_lines', 'treasury_movements',
        'inventory_levels', 'stock_movements', 'inventory_openings', 'inventory_cost_layers',
        'inventory_layer_allocations', 'inventory_inspections', 'expenses', 'expense_attachments',
        'supplier_procurements', 'supplier_quantity_reservations', 'delivery_batches',
        'delivery_assignments', 'courier_settlements', 'courier_financial_adjustments',
        'delivery_company_collections', 'delivery_company_settlements',
        'delivery_company_settlement_allocations', 'exchange_rates',
    ];

    public function run(): void
    {
        $connection = DB::connection();
        $database = strtolower((string) $connection->getDatabaseName());
        if (! app()->environment(['local', 'testing']) || $connection->getDriverName() !== 'mysql'
            || ! in_array(strtolower((string) $connection->getConfig('host')), ['127.0.0.1', 'localhost', '::1'], true)
            || ! str_contains($database, 'test') || str_contains($database, 'prod')) {
            throw new RuntimeException('البذرة التجريبية تتطلب بيئة local/testing وقاعدة MariaDB اختبارية معزولة على الجهاز المحلي.');
        }

        $this->call(DatabaseSeeder::class);
        $actor = User::query()->where('email', config('kokshoping.admin.email'))->firstOrFail();
        $this->seedDemo($actor);

        $this->command?->info('العرض: 1000 SYP جديدة = 1 USD. تمويل موثق للمدفوعات فقط: 95 USD و12000 SYP مقابل رأس المال، وليس رصيداً مخفياً.');
    }

    public function seedApprovedProduction(User $actor): void
    {
        if (! app()->isProduction() || ! app()->isDownForMaintenance() || ! $actor->is_active
            || ! $actor->hasRole('Super Admin') || ! $actor->can('accounting.configuration.manage')) {
            throw new RuntimeException('يتطلب العرض الإنتاجي وضع الصيانة ومديراً أعلى نشطاً ومصرحاً له.');
        }

        $this->seedDemo($actor, requireEmptyTransactions: true);
    }

    private function seedDemo(User $actor, bool $requireEmptyTransactions = false): void
    {
        $telegram = app(TelegramService::class);
        $http = Http::getFacadeRoot();
        app()->instance(TelegramService::class, new class extends TelegramService
        {
            public function enabledFor(string $event): bool
            {
                return false;
            }

            public function send(string $message): void
            {
                throw new RuntimeException('الإرسال الخارجي معطّل أثناء إنشاء بيانات العرض.');
            }
        });
        Http::swap((new HttpFactory)->preventStrayRequests());

        try {
            Queue::fake([SendTelegramMessage::class]);
            DB::transaction(function () use ($actor, $requireEmptyTransactions): void {
                if ($requireEmptyTransactions) {
                    $this->assertProductionDatabaseIsEmpty();
                }
                if (! $actor->hasRole('Super Admin')) {
                    throw new RuntimeException('يلزم مدير أعلى مخوّل؛ لم تُغيّر الصلاحيات القائمة.');
                }
                if (Order::query()->where('idempotency_key', $this->key('order-1'))->exists()) {
                    $this->assertComplete();

                    return;
                }
                if (PurchaseInvoice::query()->where('supplier_invoice_number', 'QD-PI-1')->exists()
                    || Product::query()->where('slug', 'quick-demo-lamp')->exists()) {
                    throw new RuntimeException('وجدت بيانات عرض جزئية؛ راجعها قبل إعادة التشغيل.');
                }

                $rate = ExchangeRate::query()->where('source_reference', self::PREFIX.'FX')->first();
                $rate ??= app(ExchangeRateService::class)->record('SYP', 'USD', '0.001000000000', ExchangeRateType::Accounting,
                    today()->toDateString(), 'سعر تجريبي معلن: 1000 ليرة جديدة = 1 دولار؛ غير صالح للمعاملات الحقيقية', $actor, self::PREFIX.'FX');
                if ($rate->rate !== '0.001000000000') {
                    throw new RuntimeException('سعر العرض الموجود مختلف؛ لن يُستبدل سعر تاريخي.');
                }
                $warehouse = Warehouse::query()->where('code', 'MAIN')->firstOrFail();
                $unit = Unit::query()->where('symbol', 'pc')->firstOrFail();
                $category = Category::query()->where('slug', 'home')->firstOrFail();
                $capital = Account::query()->where('code', 'KOK-E-CAPITAL')->firstOrFail();
                $usdCash = $this->cashbox('USD');
                $sypCash = $this->cashbox('SYP');
                $this->fund($usdCash, '95.0000', $capital, $actor);
                $this->fund($sypCash, '12000.0000', $capital, $actor, $rate, SypDenomination::New);

                $suppliers = [
                    Supplier::query()->create(['code' => 'QD-SUP-1', 'name' => 'مورد المنزل التجريبي', 'phone' => '0933000101', 'status' => 'active']),
                    Supplier::query()->create(['code' => 'QD-SUP-2', 'name' => 'مورد الأدوات التجريبي', 'phone' => '0933000102', 'status' => 'active']),
                ];
                $customers = [
                    Customer::query()->create(['code' => 'QD-CUS-1', 'name' => 'أحمد سامر الخطيب', 'phone' => '0933000201', 'phone_normalized' => '+963933000201', 'status' => 'active']),
                    Customer::query()->create(['code' => 'QD-CUS-2', 'name' => 'ريم خالد محمود', 'phone' => '0933000202', 'phone_normalized' => '+963933000202', 'status' => 'active']),
                    Customer::query()->create(['code' => 'QD-CUS-3', 'name' => 'ليلى فراس حسن', 'phone' => '0933000203', 'phone_normalized' => '+963933000203', 'status' => 'active']),
                ];
                $variants = [
                    $this->product('lamp', 'مصباح مكتب عملي', 'QD-LAMP', '20.0000', '21000.0000', $category, $unit),
                    $this->product('mug', 'كوب خزفي متين', 'QD-MUG', '12.0000', '12000.0000', $category, $unit),
                    $this->product('tray', 'صينية تقديم خشبية', 'QD-TRAY', '12.0000', '12500.0000', $category, $unit),
                ];
                $creation = app(InvoiceCreationService::class);
                foreach ([
                    [$suppliers[0], $variants[0], 'USD', '8.0000', 'QD-PI-1'],
                    [$suppliers[1], $variants[1], 'SYP', '6000.0000', 'QD-PI-2'],
                    [$suppliers[0], $variants[2], 'USD', '5.0000', 'QD-PI-3'],
                ] as [$supplier, $variant, $currency, $cost, $number]) {
                    $lines = [['variant_id' => $variant->id, 'quantity' => '10.0000', 'unit_cost' => $cost]];
                    if ($number === 'QD-PI-3') {
                        $lines[] = ['variant_id' => $variants[0]->id, 'quantity' => '5.0000', 'unit_cost' => '9.0000'];
                    }
                    $invoice = $creation->createPurchase($supplier, $warehouse, today()->toDateString(), $currency,
                        $lines, $actor,
                        supplierNumber: $number, notes: self::PREFIX.$number,
                        sypDenomination: $currency === 'SYP' ? SypDenomination::New : null);
                    app(PurchaseInvoiceService::class)->post($invoice, $actor, true);
                }
                $payments = app(PaymentService::class);
                $this->pay($payments, PurchaseInvoice::query()->where('supplier_invoice_number', 'QD-PI-2')->firstOrFail(),
                    $sypCash, '12000.0000', $actor, 'purchase-2', SypDenomination::New);
                $this->pay($payments, PurchaseInvoice::query()->where('supplier_invoice_number', 'QD-PI-3')->firstOrFail(),
                    $usdCash, '95.0000', $actor, 'purchase-3');

                $unpaid = $creation->createSale($customers[0], $warehouse, today()->toDateString(), 'USD',
                    [['variant_id' => $variants[0]->id, 'quantity' => '2.0000', 'unit_price' => '20.0000']], $actor,
                    notes: self::PREFIX.'SALE-1');
                app(SalesInvoiceService::class)->post($unpaid, $actor, true);
                $paid = $creation->createSale($customers[1], $warehouse, today()->toDateString(), 'SYP',
                    [['variant_id' => $variants[1]->id, 'quantity' => '2.0000', 'unit_price' => '12000.0000']], $actor,
                    notes: self::PREFIX.'SALE-2', sypDenomination: SypDenomination::New);
                app(SalesInvoiceService::class)->post($paid, $actor, true);
                $this->pay($payments, $paid, $sypCash, '24000.0000', $actor, 'sale-2', SypDenomination::New);

                $company = DeliveryCompany::query()->create(['name' => 'شركة التوصيل التجريبية', 'is_active' => true]);
                $method = ShippingMethod::query()->create(['name' => 'توصيل تجريبي داخل المدينة', 'delivery_company_id' => $company->id, 'is_active' => true]);
                $area = ShippingArea::query()->create(['shipping_method_id' => $method->id, 'name' => 'دمشق - المركز',
                    'currency_code' => 'USD', 'price' => '0.0000', 'is_active' => true]);
                $stages = [OrderStatus::Confirmed, OrderStatus::Processing, OrderStatus::Shipped, OrderStatus::Delivered];
                foreach ([OrderStatus::Pending, ...$stages] as $index => $target) {
                    $customer = $customers[$index % 3];
                    $order = app(StorefrontOrderService::class)->place([$variants[2]->id => 1], [
                        'name' => $customer->name, 'phone' => $customer->phone,
                        'address' => 'دمشق، شارع الحمراء، بناء 12، الطابق الثاني',
                        'shipping_method_id' => $method->id, 'shipping_area_id' => $area->id,
                        'payment_method' => PaymentMethod::CashOnDelivery->value,
                        'notes' => self::PREFIX.'ORDER-'.($index + 1),
                    ], $this->key('order-'.($index + 1)));
                    foreach (array_slice($stages, 0, $index) as $stage) {
                        $order = app(OrderService::class)->transition($order, $stage, $actor);
                    }
                    if ($target === OrderStatus::Delivered) {
                        $receivables = app(DeliveryCompanyReceivableService::class);
                        $collection = DeliveryCompanyCollection::query()->where('order_id', $order->id)->firstOrFail();
                        $receivables->settle($company, $usdCash, '6.0000', null, [$collection->id => '6.0000'],
                            'QD-COD-RECEIPT-1', $actor, $this->key('settlement'));
                    }
                }
                $this->assertComplete();
            }, attempts: 3);
        } finally {
            app()->instance(TelegramService::class, $telegram);
            Http::swap($http);
        }
    }

    private function assertProductionDatabaseIsEmpty(): void
    {
        $configuration = AccountingConfiguration::query()->lockForUpdate()->first();
        if ($configuration === null || $configuration->activated_at === null || $configuration->functional_currency_code !== 'USD') {
            throw new RuntimeException('فعّل المحاسبة بعملة USD وفترة مالية مفتوحة عبر التهيئة الإنتاجية قبل بيانات العرض.');
        }

        foreach (self::TRANSACTION_TABLES as $table) {
            if (! Schema::hasTable($table) || DB::table($table)->exists()) {
                throw new RuntimeException('قاعدة المعاملات ليست فارغة أو ترحيلاتها غير مكتملة: '.$table.'. لم تُضف بيانات عرض.');
            }
        }

        if (TreasuryAccount::query()->where('balance', '!=', '0')->orWhere('functional_balance', '!=', '0')->exists()) {
            throw new RuntimeException('توجد أرصدة خزائن؛ لا يمكن إضافة تمويل العرض إلى أرصدة حقيقية.');
        }
    }

    private function product(string $slug, string $name, string $sku, string $price, string $priceSyp, Category $category, Unit $unit): ProductVariant
    {
        $product = Product::query()->create(['category_id' => $category->id, 'unit_id' => $unit->id, 'name' => $name,
            'slug' => 'quick-demo-'.$slug, 'sku_base' => $sku, 'type' => ProductType::Physical,
            'status' => ProductStatus::Active, 'price' => $price, 'price_syp' => $priceSyp, 'track_inventory' => true, 'published_at' => now()]);

        return ProductVariant::query()->create(['product_id' => $product->id, 'name' => 'القياسي', 'sku' => $sku.'-STD',
            'option_signature' => 'default', 'price' => $price, 'track_inventory' => true, 'is_active' => true]);
    }

    private function cashbox(string $currency): TreasuryAccount
    {
        return TreasuryAccount::query()->where('currency_code', $currency)->where('type', 'cashbox')
            ->where('fund_ownership', 'platform')->where('is_active', true)->sole();
    }

    private function fund(TreasuryAccount $cashbox, string $amount, Account $capital, User $actor,
        ?ExchangeRate $rate = null, ?SypDenomination $denomination = null): void
    {
        app(TreasuryService::class)->deposit($cashbox, $amount, today()->toDateString(), $capital, $actor,
            $this->key('capital-'.$cashbox->currency_code), $rate, $denomination,
            'تمويل تجريبي موثق للمدفوعات؛ لا يمثل رأس مال فعلياً');
    }

    private function pay(PaymentService $service, PurchaseInvoice|SalesInvoice $invoice, TreasuryAccount $cashbox,
        string $amount, User $actor, string $suffix, ?SypDenomination $denomination = null): void
    {
        $service->registerInvoicePayment($invoice, $cashbox, $amount, PaymentMethod::Cash, $actor,
            now()->startOfSecond()->toDateTimeString(), $this->key('payment-'.$suffix), $denomination,
            self::PREFIX.$suffix);
    }

    private function key(string $suffix): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_DNS, self::PREFIX.$suffix)->toString();
    }

    private function assertComplete(): void
    {
        if (PurchaseInvoice::query()->where('supplier_invoice_number', 'like', 'QD-PI-%')->count() !== 3
            || SalesInvoice::query()->where('notes', 'like', self::PREFIX.'SALE-%')->count() !== 2
            || Order::query()->where('notes', 'like', self::PREFIX.'ORDER-%')->count() !== 5
            || SalesInvoice::query()->whereHas('order', fn ($query) => $query->where('idempotency_key', $this->key('order-5')))->count() !== 1) {
            throw new RuntimeException('بيانات العرض غير مكتملة؛ لم تُنشأ معاملات مكررة.');
        }
    }
}
