<?php

namespace Database\Seeders;

use App\Enums\FulfillmentMode;
use App\Enums\InventoryMovementType;
use App\Enums\OrderStatus;
use App\Enums\PartyStatus;
use App\Enums\PaymentAttemptStatus;
use App\Enums\ProductStatus;
use App\Enums\ProductType;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryService;
use App\Services\OrderService;
use App\Services\PhoneNormalizer;
use App\Services\StorefrontOrderService;
use App\Services\StorefrontPaymentService;
use App\Services\SupplierFulfillmentService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use LogicException;
use Ramsey\Uuid\Uuid;

class DemoStoreSeeder extends Seeder
{
    private const PREFIX = 'demo-store-';

    public function run(): void
    {
        $this->assertSafeTarget();

        DB::transaction(function (): void {
            $categories = $this->seedCategories();
            $brands = $this->seedBrands();
            $suppliers = $this->seedSuppliers();
            $customers = $this->seedCustomers();
            $unit = Unit::query()->where('symbol', 'pc')->firstOrFail();
            $warehouse = Warehouse::query()->where('code', 'MAIN')->firstOrFail();
            $actor = User::query()->get()->first(fn (User $user): bool => $user->can('supplier_availability.manage'));
            $products = $this->seedProducts($categories, $brands, $suppliers, $warehouse, $actor, $unit);

            if ($actor !== null) {
                $this->seedSupplierAvailability($products, $suppliers, $actor);
            }

            $this->seedOrders($products, $customers, $actor);
        }, attempts: 3);
    }

    /** @param array<string, Category> $categories @return array<string, Category> */
    private function seedCategories(): array
    {
        $parents = Category::query()->whereIn('slug', ['electronics', 'home', 'fashion', 'other'])->get()->keyBy('slug');
        $definitions = [
            ['phones', 'هواتف وإكسسوارات ذكية', 'هواتف وأدوات استخدام يومي، مع مواصفات واضحة لكل خيار.', 'electronics'],
            ['audio', 'الصوتيات والسماعات', 'سماعات وملحقات صوت للاستخدام المنزلي والتنقل.', 'electronics'],
            ['computers', 'الحواسيب والملحقات', 'ملحقات عملية للعمل والدراسة والأجهزة المحمولة.', 'electronics'],
            ['home-kitchen', 'المنزل والمطبخ', 'أدوات منزلية مختارة للاستخدام اليومي والتنظيم.', 'home'],
            ['lighting', 'الإضاءة المنزلية', 'مصابيح وحلول إضاءة للاستخدام الداخلي.', 'home'],
            ['personal-care', 'العناية الشخصية', 'أدوات عناية شخصية واستخدام منزلي.', 'other'],
            ['fashion-accessories', 'الأزياء والإكسسوارات', 'قطع وإكسسوارات يومية بمقاسات وخامات موضحة.', 'fashion'],
            ['office', 'المكتب والقرطاسية', 'مستلزمات مكتبية ودراسية أساسية.', 'other'],
        ];

        $result = [];
        foreach ($definitions as $index => [$slug, $name, $description, $parentSlug]) {
            $parent = $parents->get($parentSlug);
            if ($parent === null) {
                throw new LogicException("Missing reference category [$parentSlug]. Run ReferenceDataSeeder first.");
            }

            $result[$slug] = Category::query()->firstOrCreate(
                ['slug' => self::PREFIX.$slug],
                ['parent_id' => $parent->id, 'name' => $name, 'description' => $description, 'is_active' => true, 'sort_order' => $index + 1],
            );
        }

        return $result;
    }

    /** @return array<string, Brand> */
    private function seedBrands(): array
    {
        $definitions = [
            'madar' => 'مدار', 'nabd' => 'نبض', 'rawasi' => 'رواسي', 'baytna' => 'بيتنا',
            'sana' => 'سَنا', 'layali' => 'ليالي', 'khayt' => 'خيط', 'midad' => 'مداد',
        ];

        $brands = [];
        foreach ($definitions as $slug => $name) {
            $brands[$slug] = Brand::query()->firstOrCreate(
                ['slug' => self::PREFIX.$slug],
                ['name' => $name, 'description' => 'علامة افتراضية لبيانات العرض المحلية، وليست علامة تجارية حقيقية أو اعتماداً من مصنع.', 'is_active' => true],
            );
        }

        return $brands;
    }

    /** @return array<string, Supplier> */
    private function seedSuppliers(): array
    {
        $definitions = [
            ['s001', 'مؤسسة المدار للتجهيزات', 'سامر الخطيب', '963944100101', 'دمشق - شارع الثورة'],
            ['s002', 'مستودع نبض للصوتيات', 'رنا درويش', '963944100102', 'حلب - الجميلية'],
            ['s003', 'شركة رواسي للأدوات المنزلية', 'مازن الحسن', '963944100103', 'حمص - الدبلان'],
            ['s004', 'مركز بيتنا للتوريدات', 'هبة منصور', '963944100104', 'اللاذقية - المشروع العاشر'],
            ['s005', 'مؤسسة سنا للإضاءة', 'فادي العلي', '963944100105', 'طرطوس - شارع الثورة'],
            ['s006', 'مستودع خيط للأزياء', 'ميساء عثمان', '963944100106', 'حماة - الحاضر'],
        ];

        $suppliers = [];
        foreach ($definitions as [$code, $name, $contact, $phone, $address]) {
            $suppliers[$code] = Supplier::query()->firstOrCreate(
                ['code' => 'DEMO-SUP-'.$code],
                [
                    'name' => $name,
                    'contact_person' => $contact,
                    'phone' => '+'.$phone,
                    'email' => 'supplier.'.$code.'@example.test',
                    'address' => $address,
                    'status' => PartyStatus::Active,
                    'notes' => 'جهة افتراضية لبيانات التطوير فقط؛ لا تمثل مورداً حقيقياً.',
                ],
            );
        }

        return $suppliers;
    }

    /** @return list<Customer> */
    private function seedCustomers(): array
    {
        $names = [
            'ليان الحسن', 'عمر خليل', 'نور شريف', 'كريم منصور', 'سارة درويش', 'يزن حموي', 'ريم ناصر', 'جود العلي',
            'رامي حداد', 'تالا مراد', 'آدم ياسين', 'ميرا الخطيب', 'لؤي سليم', 'هلا عثمان', 'فراس صباغ', 'دانا المصري',
            'مازن كنعان', 'رنا شاهين', 'سامر عبود', 'لمى بركات', 'باسل حمود', 'ياسمين ديب', 'جاد حنا', 'ملك قاسم',
            'أنس زيدان', 'ديما عيسى', 'سليم فارس', 'بيان طه', 'هادي منصور', 'سلمى مرعي',
        ];
        $cities = ['دمشق', 'حلب', 'حمص', 'اللاذقية', 'حماة', 'طرطوس', 'درعا', 'السويداء'];
        $phones = app(PhoneNormalizer::class);
        $customers = [];

        foreach ($names as $index => $name) {
            $number = 963944200000 + $index + 1;
            $phone = $phones->normalize((string) $number);
            $customer = Customer::query()->firstOrCreate(
                ['code' => sprintf('DEMO-CUS-%04d', $index + 1)],
                [
                    'name' => $name,
                    'phone' => $phone,
                    'phone_normalized' => $phone,
                    'email' => sprintf('customer.%02d@example.test', $index + 1),
                    'status' => PartyStatus::Active,
                    'notes' => 'حساب افتراضي لبيانات التطوير المحلية.',
                ],
            );
            $city = $cities[$index % count($cities)];
            CustomerAddress::query()->firstOrCreate(
                ['customer_id' => $customer->id, 'label' => 'عنوان تجريبي أساسي'],
                [
                    'contact_name' => $name,
                    'phone' => $phone,
                    'country' => 'SY',
                    'city' => $city,
                    'area' => ['المزة', 'الشهباء', 'الإنشاءات', 'الزراعة'][$index % 4],
                    'address_line' => 'عنوان سكني افتراضي رقم '.($index + 1).'، '.$city,
                    'is_default' => true,
                ],
            );
            $customers[] = $customer;
        }

        return $customers;
    }

    /** @param array<string, Category> $categories @param array<string, Brand> $brands @param array<string, Supplier> $suppliers @return array<string, array{product: Product, variant: ProductVariant, supplier_key: ?string, status: ?string, availability_quantity: string}> */
    private function seedProducts(array $categories, array $brands, array $suppliers, Warehouse $warehouse, ?User $actor, Unit $unit): array
    {
        $result = [];
        foreach ($this->catalogue() as $index => $item) {
            $mode = $item['supplier'] === null ? FulfillmentMode::StockOwned : FulfillmentMode::SupplierSourced;
            $price = number_format($item['price'], 4, '.', '');
            $cost = number_format($item['cost'], 4, '.', '');
            $product = Product::query()->firstOrCreate(
                ['slug' => self::PREFIX.$item['slug']],
                [
                    'category_id' => $categories[$item['category']]->id,
                    'brand_id' => $brands[$item['brand']]->id,
                    'unit_id' => $unit->id,
                    'name' => $item['name'],
                    'sku_base' => 'DEMO-'.strtoupper(str_replace('-', '', $item['slug'])),
                    'type' => ProductType::Physical,
                    'status' => ProductStatus::Active,
                    'short_description' => $item['summary'],
                    'description' => $item['description'],
                    'cost' => $cost,
                    'price' => $price,
                    'compare_at_price' => $item['compare'] === null ? null : number_format($item['compare'], 4, '.', ''),
                    'track_inventory' => true,
                    'fulfillment_mode' => $mode,
                    'is_featured' => $index < 6,
                    'published_at' => now()->subDays(2)->addMinutes($index * 13),
                    'seo_title' => $item['name'].' | KOKSHOPING',
                    'seo_description' => $item['summary'],
                ],
            );
            $variant = ProductVariant::query()->firstOrCreate(
                ['product_id' => $product->id, 'option_signature' => 'demo-default'],
                [
                    'name' => $item['variant'],
                    'sku' => 'DEMO-V-'.strtoupper(str_replace('-', '', $item['slug'])),
                    'cost' => $cost,
                    'price' => $price,
                    'track_inventory' => true,
                    'is_active' => true,
                ],
            );

            if ($mode === FulfillmentMode::StockOwned) {
                app(InventoryService::class)->adjust(
                    $variant,
                    $warehouse,
                    (string) $item['stock'],
                    InventoryMovementType::Purchase,
                    actor: $actor?->can('inventory.adjust') ? $actor : null,
                    notes: 'بيانات مخزون تجريبية محلية؛ لا تمثل استلاماً أو شراءً حقيقياً.',
                    idempotencyKey: Uuid::uuid5(Uuid::NAMESPACE_DNS, self::PREFIX.'stock:'.$item['slug'])->toString(),
                );
            }

            $result[$item['slug']] = [
                'product' => $product,
                'variant' => $variant,
                'supplier_key' => $item['supplier'],
                'status' => $item['supplier_status'],
                'availability_quantity' => (string) $item['supplier_quantity'],
            ];
        }

        return $result;
    }

    /** @param array<string, array{product: Product, variant: ProductVariant, supplier_key: ?string, status: ?string, availability_quantity: string}> $products @param array<string, Supplier> $suppliers */
    private function seedSupplierAvailability(array $products, array $suppliers, User $actor): void
    {
        $service = app(SupplierFulfillmentService::class);
        foreach ($products as $slug => $item) {
            if ($item['supplier_key'] === null || $item['status'] === null || $item['status'] === 'unverified') {
                continue;
            }

            $availability = $item['variant']->supplierAvailability()->first();
            if ($availability !== null) {
                continue;
            }

            $service->approveAvailability(
                $item['variant'],
                $actor,
                $item['availability_quantity'],
                720,
                $suppliers[$item['supplier_key']],
                reference: 'DEMO-AVAIL-'.strtoupper($slug),
                note: 'توفر افتراضي للتجربة المحلية فقط، وليس تأكيداً من مورد حقيقي.',
            );

            if ($item['status'] === 'unavailable') {
                $service->markUnavailable($item['variant'], $actor, 'حالة غير متاح توضيحية ضمن بيانات العرض المحلية.');
            }
        }
    }

    /** @param array<string, array{product: Product, variant: ProductVariant, supplier_key: ?string, status: ?string, availability_quantity: string}> $products @param list<Customer> $customers */
    private function seedOrders(array $products, array $customers, ?User $actor): void
    {
        $plans = [];
        foreach (array_keys($products) as $slug) {
            $item = $products[$slug];
            if ($item['supplier_key'] === null) {
                $plans[] = [$slug, 1];

                continue;
            }

            if ($item['status'] === 'available' && count(array_filter($plans, fn (array $plan): bool => $products[$plan[0]]['supplier_key'] !== null)) < 8) {
                $plans[] = [$slug, 1];
            }

            if ($item['status'] === 'exhausted') {
                $plans[] = [$slug, (int) $item['availability_quantity']];
            }
        }

        foreach ($plans as $index => [$slug, $quantity]) {
            $customer = $customers[$index % count($customers)];
            $variant = $products[$slug]['variant'];
            $address = $customer->addresses()->firstOrFail();
            $idempotencyKey = Uuid::uuid5(Uuid::NAMESPACE_DNS, self::PREFIX.'order:'.sprintf('%04d', $index + 1))->toString();
            app(StorefrontOrderService::class)->place(
                [$variant->id => $quantity],
                [
                    'name' => $customer->name,
                    'phone' => $customer->phone_normalized,
                    'region' => $address->city,
                    'city' => $address->city,
                    'area' => $address->area,
                    'address' => $address->address_line,
                    'notes' => 'طلب تجريبي غير مدفوع؛ لا يمثل عملية بيع مكتملة.',
                    'payment_reference' => sprintf('DEMO-UNPAID-%04d', $index + 1),
                ],
                $idempotencyKey,
            );

            if ($index < 2 && $actor?->can('orders.update')) {
                $order = Order::query()->where('idempotency_key', $idempotencyKey)->firstOrFail();
                if ($order->status === OrderStatus::Pending) {
                    app(OrderService::class)->transition($order, OrderStatus::Cancelled, $actor, 'إلغاء توضيحي لطلب تجريبي غير مدفوع.');
                    $attempt = $order->paymentAttempts()->where('status', PaymentAttemptStatus::PendingVerification)->first();

                    if ($attempt !== null && str_starts_with((string) $attempt->reference, 'DEMO-UNPAID-')) {
                        app(StorefrontPaymentService::class)->reject($attempt, $actor, 'طلب عرض تجريبي؛ لا يوجد إثبات دفع حقيقي.');
                    }
                }
            }
        }
    }

    /** @return list<array{slug:string, name:string, category:string, brand:string, supplier:?string, supplier_status:?string, supplier_quantity:int, price:int, cost:int, compare:?int, summary:string, description:string, variant:string, stock:int}> */
    private function catalogue(): array
    {
        return [
            ['slug' => 'phone-entry-128', 'name' => 'هاتف مدار اليومي 128 جيجابايت', 'category' => 'phones', 'brand' => 'madar', 'supplier' => null, 'supplier_status' => null, 'supplier_quantity' => 0, 'price' => 119, 'cost' => 78, 'compare' => 139, 'summary' => 'هاتف عملي للاستخدام اليومي بشاشة واضحة وذاكرة 128 جيجابايت.', 'description' => 'هاتف تجريبي بمساحة 128 جيجابايت، وذاكرة تشغيل مناسبة للتطبيقات اليومية، وشحن عبر USB-C. السعر والخصائص لأغراض العرض المحلي فقط.', 'variant' => '128 جيجابايت، رمادي', 'stock' => 12],
            ['slug' => 'phone-mid-256', 'name' => 'هاتف نبض بلس 256 جيجابايت', 'category' => 'phones', 'brand' => 'nabd', 'supplier' => null, 'supplier_status' => null, 'supplier_quantity' => 0, 'price' => 189, 'cost' => 129, 'compare' => 219, 'summary' => 'سعة أكبر وبطارية مناسبة للتنقل والتواصل طوال اليوم.', 'description' => 'نموذج هاتف متوسط الفئة بذاكرة 256 جيجابايت وشاشة كبيرة وبطارية ممتدة. لا توجد ادعاءات بعلامة أو مواصفات مصنع حقيقية.', 'variant' => '256 جيجابايت، أزرق داكن', 'stock' => 8],
            ['slug' => 'phone-power-bank', 'name' => 'بطارية متنقلة مدار 20000', 'category' => 'phones', 'brand' => 'madar', 'supplier' => null, 'supplier_status' => null, 'supplier_quantity' => 0, 'price' => 24, 'cost' => 13, 'compare' => 29, 'summary' => 'شاحن متنقل بسعة مناسبة للرحلات والاستخدام خارج المنزل.', 'description' => 'بطارية متنقلة افتراضية بسعة اسمية 20000 ملي أمبير/ساعة، مع منفذي إخراج ومؤشرات مستوى الشحن.', 'variant' => 'أسود، 20000 mAh', 'stock' => 18],
            ['slug' => 'phone-cable', 'name' => 'كابل شحن نبض USB-C متين', 'category' => 'phones', 'brand' => 'nabd', 'supplier' => null, 'supplier_status' => null, 'supplier_quantity' => 0, 'price' => 7, 'cost' => 2, 'compare' => null, 'summary' => 'كابل يومي بطول مترين للاستخدام المنزلي والمكتبي.', 'description' => 'كابل شحن ونقل بيانات بطول مترين، بغلاف مرن ورؤوس USB-C. منتج تجريبي دون ادعاء توافق شامل مع كل الأجهزة.', 'variant' => 'USB-C، طول 2 م', 'stock' => 30],
            ['slug' => 'earbuds-wireless', 'name' => 'سماعات نبض لاسلكية مدمجة', 'category' => 'audio', 'brand' => 'nabd', 'supplier' => null, 'supplier_status' => null, 'supplier_quantity' => 0, 'price' => 32, 'cost' => 19, 'compare' => 39, 'summary' => 'سماعات خفيفة مع علبة شحن للاستخدام اليومي والمكالمات.', 'description' => 'سماعات أذن لاسلكية افتراضية، بعلبة شحن مدمجة ووسادات متعددة المقاس. مدة التشغيل تقريبية في نموذج بيانات العرض.', 'variant' => 'أبيض، علبة شحن', 'stock' => 14],
            ['slug' => 'headphones-overear', 'name' => 'سماعة رواسي عازلة فوق الأذن', 'category' => 'audio', 'brand' => 'rawasi', 'supplier' => null, 'supplier_status' => null, 'supplier_quantity' => 0, 'price' => 46, 'cost' => 27, 'compare' => 55, 'summary' => 'وسائد مريحة وتصميم محيطي للاستماع والعمل عن بعد.', 'description' => 'سماعة رأس سلكية افتراضية بوسائد مبطنة وميكروفون مدمج وسلك قابل للفصل. مناسبة للمكتب والدراسة.', 'variant' => 'أسود، مقاس موحد', 'stock' => 9],
            ['slug' => 'speaker-bluetooth', 'name' => 'مكبر صوت محمول سَنا Mini', 'category' => 'audio', 'brand' => 'sana', 'supplier' => null, 'supplier_status' => null, 'supplier_quantity' => 0, 'price' => 28, 'cost' => 16, 'compare' => 34, 'summary' => 'مكبر صغير قابل للحمل بصوت واضح للاستخدام داخل المنزل.', 'description' => 'مكبر صوت افتراضي يعمل بالبلوتوث، مع حلقة حمل وشحن USB-C. مقاومة الماء غير معتمدة في هذا النموذج.', 'variant' => 'أزرق، Mini', 'stock' => 11],
            ['slug' => 'keyboard-office', 'name' => 'لوحة مفاتيح مداد مكتبية', 'category' => 'computers', 'brand' => 'midad', 'supplier' => null, 'supplier_status' => null, 'supplier_quantity' => 0, 'price' => 21, 'cost' => 11, 'compare' => null, 'summary' => 'لوحة مفاتيح كاملة بتوصيل USB للاستخدام المكتبي اليومي.', 'description' => 'لوحة مفاتيح افتراضية بتخطيط عربي/إنجليزي، ولوحة أرقام، وكابل USB سلكي.', 'variant' => 'عربي/إنجليزي، أسود', 'stock' => 10],
            ['slug' => 'mouse-wireless', 'name' => 'فأرة رواسي لاسلكية هادئة', 'category' => 'computers', 'brand' => 'rawasi', 'supplier' => null, 'supplier_status' => null, 'supplier_quantity' => 0, 'price' => 14, 'cost' => 7, 'compare' => 18, 'summary' => 'فأرة مريحة بمستقبل USB ومستويات حساسية متعددة.', 'description' => 'فأرة لاسلكية افتراضية بمستقبل USB صغير وأزرار جانبية وعجلة تمرير. البطارية غير مرفقة في عينة العرض.', 'variant' => 'أسود، 2.4 GHz', 'stock' => 16],
            ['slug' => 'laptop-stand', 'name' => 'حامل حاسوب محمول قابل للطي', 'category' => 'computers', 'brand' => 'madar', 'supplier' => null, 'supplier_status' => null, 'supplier_quantity' => 0, 'price' => 26, 'cost' => 15, 'compare' => 31, 'summary' => 'حامل خفيف يساعد على رفع الحاسوب وتنظيم مساحة العمل.', 'description' => 'حامل مكتبي افتراضي من الألمنيوم، قابل للطي مع نقاط مانعة للانزلاق. مناسب للأجهزة المحمولة ضمن المقاسات الشائعة.', 'variant' => 'فضي، قابل للطي', 'stock' => 7],
            ['slug' => 'desk-lamp', 'name' => 'مصباح مكتب سَنا LED', 'category' => 'lighting', 'brand' => 'sana', 'supplier' => null, 'supplier_status' => null, 'supplier_quantity' => 0, 'price' => 23, 'cost' => 12, 'compare' => 28, 'summary' => 'إضاءة مكتبية قابلة للتوجيه بثلاث درجات سطوع.', 'description' => 'مصباح مكتب افتراضي بذراع قابل للتعديل وثلاث درجات سطوع ومصدر طاقة USB.', 'variant' => 'أبيض، USB', 'stock' => 13],
            ['slug' => 'storage-organizer', 'name' => 'منظم بيتنا متعدد الاستخدام', 'category' => 'home-kitchen', 'brand' => 'baytna', 'supplier' => null, 'supplier_status' => null, 'supplier_quantity' => 0, 'price' => 12, 'cost' => 5, 'compare' => null, 'summary' => 'صندوق تخزين خفيف لترتيب الأدراج والأرفف.', 'description' => 'منظم منزلي افتراضي من مادة بلاستيكية قابلة للمسح، بقياس تقريبي 30×20×12 سم.', 'variant' => 'شفاف، متوسط', 'stock' => 20],
            ['slug' => 'water-bottle', 'name' => 'قارورة حرارية بيتنا 750 مل', 'category' => 'home-kitchen', 'brand' => 'baytna', 'supplier' => null, 'supplier_status' => null, 'supplier_quantity' => 0, 'price' => 18, 'cost' => 9, 'compare' => 22, 'summary' => 'قارورة قابلة لإعادة الاستخدام بغطاء محكم وحجم عملي.', 'description' => 'قارورة افتراضية من الستانلس ستيل بسعة 750 مل وغطاء لولبي. مدة حفظ الحرارة غير محددة بعينة العرض.', 'variant' => 'أخضر، 750 مل', 'stock' => 12],
            ['slug' => 'cotton-tshirt', 'name' => 'قميص خيط قطني يومي', 'category' => 'fashion-accessories', 'brand' => 'khayt', 'supplier' => null, 'supplier_status' => null, 'supplier_quantity' => 0, 'price' => 16, 'cost' => 8, 'compare' => 20, 'summary' => 'قميص قطني بقصة بسيطة للاستخدام اليومي.', 'description' => 'قميص تجريبي من مزيج قطني، بقصة مستقيمة وألوان هادئة. يتوفر هذا الخيار بمقاس L؛ يرجى الرجوع لجدول المقاسات قبل الطلب.', 'variant' => 'كحلي، L', 'stock' => 15],
            ['slug' => 'wallet-cardholder', 'name' => 'محفظة خيط للبطاقات', 'category' => 'fashion-accessories', 'brand' => 'khayt', 'supplier' => null, 'supplier_status' => null, 'supplier_quantity' => 0, 'price' => 13, 'cost' => 6, 'compare' => null, 'summary' => 'حافظة صغيرة للبطاقات والنقود للاستخدام اليومي.', 'description' => 'محفظة افتراضية بخانات بطاقات متعددة وجيب داخلي، مصنوعة من خامة صناعية سهلة التنظيف.', 'variant' => 'بني، مقاس موحد', 'stock' => 9],
            ['slug' => 'notebook-set', 'name' => 'دفتر مداد سلكي مع أقلام', 'category' => 'office', 'brand' => 'midad', 'supplier' => null, 'supplier_status' => null, 'supplier_quantity' => 0, 'price' => 9, 'cost' => 4, 'compare' => 11, 'summary' => 'مجموعة مكتبية بسيطة للكتابة والتدوين اليومي.', 'description' => 'دفتر تجريبي من 120 ورقة بقياس A5 مع قلمين جافين. الألوان عشوائية ضمن المجموعة.', 'variant' => 'A5، 120 ورقة', 'stock' => 22],

            ['slug' => 'phone-premium-512', 'name' => 'هاتف رواسي برو 512 جيجابايت', 'category' => 'phones', 'brand' => 'rawasi', 'supplier' => 's001', 'supplier_status' => 'available', 'supplier_quantity' => 8, 'price' => 389, 'cost' => 295, 'compare' => 429, 'summary' => 'هاتف بشاشة كبيرة وسعة تخزين واسعة للاستخدام المتقدم.', 'description' => 'نموذج هاتف افتراضي بسعة 512 جيجابايت وشاشة OLED وبطارية كبيرة. التفاصيل لأغراض العرض ولا تمثل طرازاً حقيقياً.', 'variant' => '512 جيجابايت، أسود'],
            ['slug' => 'tablet-study-128', 'name' => 'جهاز لوحي مدار للدراسة 128', 'category' => 'phones', 'brand' => 'madar', 'supplier' => 's001', 'supplier_status' => 'available', 'supplier_quantity' => 10, 'price' => 219, 'cost' => 159, 'compare' => 249, 'summary' => 'شاشة واسعة مناسبة للقراءة والدراسة ومشاهدة المحتوى.', 'description' => 'جهاز لوحي افتراضي بشاشة 10 بوصات وذاكرة 128 جيجابايت ودعم قلم متوافق يباع منفصلاً.', 'variant' => '128 جيجابايت، فضي'],
            ['slug' => 'charger-gan', 'name' => 'شاحن سريع نبض 65 واط', 'category' => 'phones', 'brand' => 'nabd', 'supplier' => 's002', 'supplier_status' => 'available', 'supplier_quantity' => 12, 'price' => 29, 'cost' => 16, 'compare' => 35, 'summary' => 'شاحن جداري متعدد المنافذ للأجهزة المتوافقة.', 'description' => 'شاحن افتراضي بقدرة قصوى 65 واط ومنفذي USB-C ومنفذ USB-A. القدرة الفعلية تعتمد على الجهاز والكابل.', 'variant' => '65 واط، أبيض'],
            ['slug' => 'phone-case', 'name' => 'غطاء هاتف مدار مقاوم للصدمات', 'category' => 'phones', 'brand' => 'madar', 'supplier' => 's001', 'supplier_status' => 'unavailable', 'supplier_quantity' => 7, 'price' => 11, 'cost' => 4, 'compare' => 14, 'summary' => 'غطاء حماية مرن مع حواف مرتفعة حول الشاشة والكاميرا.', 'description' => 'غطاء هاتف افتراضي شفاف من مادة مرنة. المقاس في هذا النموذج غير مرتبط بجهاز محدد؛ الحالة غير متاح من المورد.', 'variant' => 'شفاف، مقاس عام'],
            ['slug' => 'smart-watch', 'name' => 'ساعة نبض ذكية للأنشطة اليومية', 'category' => 'phones', 'brand' => 'nabd', 'supplier' => 's002', 'supplier_status' => 'available', 'supplier_quantity' => 6, 'price' => 57, 'cost' => 34, 'compare' => 69, 'summary' => 'ساعة بواجهة لمس وتنبيهات نشاط ومزامنة هاتف.', 'description' => 'ساعة ذكية افتراضية مع سوار قابل للتبديل وتنبيهات أساسية. التوافق والميزات الفعلية نموذجية وغير مرتبطة بمصنع.', 'variant' => 'أسود، سوار سيليكون'],
            ['slug' => 'earbuds-sport', 'name' => 'سماعات نبض رياضية بخطاف تثبيت', 'category' => 'audio', 'brand' => 'nabd', 'supplier' => 's002', 'supplier_status' => 'available', 'supplier_quantity' => 9, 'price' => 38, 'cost' => 23, 'compare' => 45, 'summary' => 'تصميم ثابت للأذن أثناء المشي والتمارين الخفيفة.', 'description' => 'سماعات لاسلكية افتراضية بخطافات أذن وعلبة شحن. لا تتضمن عينة البيانات تصنيف مقاومة ماء معتمداً.', 'variant' => 'أسود، رياضي'],
            ['slug' => 'microphone-usb', 'name' => 'ميكروفون رواسي USB للمكتب', 'category' => 'audio', 'brand' => 'rawasi', 'supplier' => 's002', 'supplier_status' => 'available', 'supplier_quantity' => 4, 'price' => 49, 'cost' => 31, 'compare' => 59, 'summary' => 'ميكروفون مكتبي للتسجيل والاجتماعات عن بعد.', 'description' => 'ميكروفون USB افتراضي مع قاعدة مكتبية ومرشح صوت بسيط. مناسب للاجتماعات والتسجيل المنزلي.', 'variant' => 'أسود، USB'],
            ['slug' => 'webcam-hd', 'name' => 'كاميرا ويب سَنا HD', 'category' => 'computers', 'brand' => 'sana', 'supplier' => 's005', 'supplier_status' => 'available', 'supplier_quantity' => 7, 'price' => 36, 'cost' => 22, 'compare' => 43, 'summary' => 'كاميرا ويب بغطاء خصوصية وتثبيت أعلى الشاشة.', 'description' => 'كاميرا ويب افتراضية بدقة عرض 1080p وميكروفون مدمج ووصلة USB. الأداء يعتمد على الجهاز والاتصال.', 'variant' => '1080p، أسود'],
            ['slug' => 'ssd-external-1tb', 'name' => 'قرص رواسي خارجي 1 تيرابايت', 'category' => 'computers', 'brand' => 'rawasi', 'supplier' => 's001', 'supplier_status' => 'available', 'supplier_quantity' => 5, 'price' => 84, 'cost' => 62, 'compare' => 99, 'summary' => 'مساحة تخزين خارجية محمولة للنسخ والملفات.', 'description' => 'قرص تخزين خارجي افتراضي بسعة اسمية 1 تيرابايت ووصلة USB-C. لا تتضمن البيانات ضماناً مصنعياً.', 'variant' => '1 تيرابايت، USB-C'],
            ['slug' => 'router-home', 'name' => 'موجه بيتنا اللاسلكي AC1200', 'category' => 'computers', 'brand' => 'baytna', 'supplier' => 's003', 'supplier_status' => 'available', 'supplier_quantity' => 6, 'price' => 44, 'cost' => 29, 'compare' => 52, 'summary' => 'تغطية منزلية أساسية مع نطاقي اتصال لاسلكي.', 'description' => 'موجه إنترنت افتراضي بمعيار AC1200 وأربعة منافذ LAN. سرعة الشبكة الفعلية تعتمد على مزود الخدمة والأجهزة.', 'variant' => 'AC1200، أبيض'],
            ['slug' => 'vacuum-handheld', 'name' => 'مكنسة بيتنا يدوية لاسلكية', 'category' => 'home-kitchen', 'brand' => 'baytna', 'supplier' => 's004', 'supplier_status' => 'available', 'supplier_quantity' => 3, 'price' => 63, 'cost' => 43, 'compare' => 75, 'summary' => 'مكنسة صغيرة لتنظيف السيارة والزوايا المنزلية.', 'description' => 'مكنسة يدوية افتراضية بملحقين للفوهة وفلتر قابل للفك والتنظيف. زمن التشغيل تقديري في عينة العرض.', 'variant' => 'رمادي، لاسلكي'],
            ['slug' => 'kettle-electric', 'name' => 'غلاية بيتنا الكهربائية 1.7 لتر', 'category' => 'home-kitchen', 'brand' => 'baytna', 'supplier' => 's003', 'supplier_status' => 'available', 'supplier_quantity' => 8, 'price' => 31, 'cost' => 19, 'compare' => 37, 'summary' => 'غلاية بسعة منزلية مع إيقاف تلقائي بعد الغليان.', 'description' => 'غلاية كهربائية افتراضية بسعة 1.7 لتر وقاعدة دوارة ومؤشر مستوى ماء.', 'variant' => 'ستانلس، 1.7 لتر'],
            ['slug' => 'pan-nonstick', 'name' => 'مقلاة رواسي غير لاصقة 28 سم', 'category' => 'home-kitchen', 'brand' => 'rawasi', 'supplier' => 's003', 'supplier_status' => 'unavailable', 'supplier_quantity' => 4, 'price' => 27, 'cost' => 16, 'compare' => 33, 'summary' => 'مقلاة متوسطة للاستخدام اليومي على مواقد متوافقة.', 'description' => 'مقلاة افتراضية بقطر 28 سم وطبقة غير لاصقة ومقبض عازل. التوافق مع المواقد التحريضية غير مؤكد.', 'variant' => 'قطر 28 سم'],
            ['slug' => 'storage-jars', 'name' => 'مجموعة أوعية بيتنا للمطبخ', 'category' => 'home-kitchen', 'brand' => 'baytna', 'supplier' => 's004', 'supplier_status' => 'available', 'supplier_quantity' => 10, 'price' => 19, 'cost' => 10, 'compare' => 23, 'summary' => 'ثلاث عبوات شفافة لتنظيم المكونات الجافة.', 'description' => 'مجموعة افتراضية من ثلاث عبوات تخزين بغطاء محكم، بأحجام مختلفة للمطبخ.', 'variant' => '3 قطع، شفاف'],
            ['slug' => 'desk-chair-pad', 'name' => 'وسادة مكتب بيتنا للجلوس', 'category' => 'home-kitchen', 'brand' => 'baytna', 'supplier' => 's003', 'supplier_status' => 'unverified', 'supplier_quantity' => 0, 'price' => 22, 'cost' => 12, 'compare' => null, 'summary' => 'وسادة خفيفة للاستخدام على الكراسي المنزلية.', 'description' => 'وسادة جلوس افتراضية بحشوة متوسطة وغطاء قابل للمسح. هذا المنتج بانتظار تأكيد توفر المورد ولا يقبل الطلب حالياً.', 'variant' => 'رمادي، مقاس عام'],
            ['slug' => 'lamp-ceiling', 'name' => 'مصباح سقفي سَنا دائري', 'category' => 'lighting', 'brand' => 'sana', 'supplier' => 's005', 'supplier_status' => 'available', 'supplier_quantity' => 5, 'price' => 41, 'cost' => 25, 'compare' => 49, 'summary' => 'مصباح داخلي بتصميم بسيط وإضاءة منتشرة.', 'description' => 'مصباح سقفي افتراضي بقطر 30 سم ومصدر LED مدمج. يحتاج التركيب إلى تجهيز كهربائي مناسب.', 'variant' => 'أبيض، 30 سم'],
            ['slug' => 'led-strip', 'name' => 'شريط إضاءة سَنا LED بطول 5 م', 'category' => 'lighting', 'brand' => 'sana', 'supplier' => 's005', 'supplier_status' => 'available', 'supplier_quantity' => 9, 'price' => 17, 'cost' => 8, 'compare' => 21, 'summary' => 'إضاءة محيطية مع وحدة تحكم بسيطة للغرفة.', 'description' => 'شريط LED افتراضي بطول خمسة أمتار مع وحدة تحكم ومحول طاقة. اللون الافتراضي أبيض دافئ.', 'variant' => '5 أمتار، أبيض دافئ'],
            ['slug' => 'face-cleanser', 'name' => 'منظف عناية يومي سَنا', 'category' => 'personal-care', 'brand' => 'sana', 'supplier' => 's004', 'supplier_status' => 'unavailable', 'supplier_quantity' => 6, 'price' => 12, 'cost' => 6, 'compare' => 15, 'summary' => 'منظف لطيف للاستخدام اليومي للبشرة العادية.', 'description' => 'منتج عناية تجريبي بعبوة 150 مل ومكونات وصفية غير طبية. يرجى قراءة الملصق الفعلي قبل الاستخدام؛ التوفر غير مؤكد.', 'variant' => 'عبوة 150 مل'],
            ['slug' => 'hair-dryer', 'name' => 'مجفف شعر ليالي بخيارين للحرارة', 'category' => 'personal-care', 'brand' => 'layali', 'supplier' => 's004', 'supplier_status' => 'available', 'supplier_quantity' => 4, 'price' => 34, 'cost' => 21, 'compare' => 40, 'summary' => 'مجفف منزلي بمقبض قابل للطي وملحق تركيز الهواء.', 'description' => 'مجفف شعر افتراضي بقدرة اسمية 1600 واط ومستويين للحرارة وملحق توجيه.', 'variant' => '1600 واط، بنفسجي'],
            ['slug' => 'electric-toothbrush', 'name' => 'فرشاة أسنان مدارية كهربائية', 'category' => 'personal-care', 'brand' => 'madar', 'supplier' => 's001', 'supplier_status' => 'unverified', 'supplier_quantity' => 0, 'price' => 26, 'cost' => 14, 'compare' => 31, 'summary' => 'فرشاة قابلة للشحن مع مؤقت تنظيف أساسي.', 'description' => 'فرشاة أسنان كهربائية افتراضية بمؤقت دقيقتين ورأس قابل للاستبدال. هذا الخيار بانتظار اعتماد توفر المورد.', 'variant' => 'أبيض، قابلة للشحن'],
            ['slug' => 'scarf-cotton', 'name' => 'وشاح خيط قطني خفيف', 'category' => 'fashion-accessories', 'brand' => 'khayt', 'supplier' => 's006', 'supplier_status' => 'available', 'supplier_quantity' => 12, 'price' => 15, 'cost' => 7, 'compare' => 19, 'summary' => 'وشاح خفيف قابل للتنسيق مع الملابس اليومية.', 'description' => 'وشاح افتراضي من مزيج قطني ناعم، بقياس تقريبي 180×70 سم. اللون الزيتي في هذا الخيار.', 'variant' => 'زيتي، 180×70 سم'],
            ['slug' => 'backpack-city', 'name' => 'حقيبة خيط يومية للمدينة', 'category' => 'fashion-accessories', 'brand' => 'khayt', 'supplier' => 's006', 'supplier_status' => 'available', 'supplier_quantity' => 7, 'price' => 39, 'cost' => 24, 'compare' => 47, 'summary' => 'حقيبة ظهر بجيوب عملية وحجرة للحاسوب المحمول.', 'description' => 'حقيبة افتراضية من قماش بوليستر، بحجرة داخلية لأجهزة حتى 15 بوصة وجيبين جانبيين.', 'variant' => 'أسود، 15 بوصة'],
            ['slug' => 'belt-classic', 'name' => 'حزام خيط كلاسيكي قابل للتعديل', 'category' => 'fashion-accessories', 'brand' => 'khayt', 'supplier' => 's006', 'supplier_status' => 'exhausted', 'supplier_quantity' => 2, 'price' => 18, 'cost' => 9, 'compare' => 22, 'summary' => 'حزام يومي بطول قابل للتعديل ومشبك معدني.', 'description' => 'حزام افتراضي بخامة صناعية ومشبك معدني، طول تقريبي 110 سم. الكمية المؤكدة محجوزة بالكامل في طلب تجريبي معلّق.', 'variant' => 'بني، 110 سم'],
            ['slug' => 'notebook-planner', 'name' => 'مخطط أسبوعي مداد مكتبي', 'category' => 'office', 'brand' => 'midad', 'supplier' => 's003', 'supplier_status' => 'available', 'supplier_quantity' => 15, 'price' => 11, 'cost' => 5, 'compare' => 14, 'summary' => 'دفتر تخطيط أسبوعي لتنظيم العمل والدراسة.', 'description' => 'مخطط افتراضي غير مؤرخ من 80 صفحة بحجم A5 مع صفحات ملاحظات وقائمة مهام.', 'variant' => 'A5، غير مؤرخ'],
            ['slug' => 'desk-organizer', 'name' => 'منظم مكتب مداد متعدد الخانات', 'category' => 'office', 'brand' => 'midad', 'supplier' => 's003', 'supplier_status' => 'available', 'supplier_quantity' => 8, 'price' => 14, 'cost' => 7, 'compare' => 17, 'summary' => 'حامل مكتبي للأقلام والأدوات الصغيرة.', 'description' => 'منظم مكتب افتراضي بخمس خانات من مادة بلاستيكية متينة، بلون رمادي محايد.', 'variant' => 'رمادي، 5 خانات'],
        ];
    }

    private function assertSafeTarget(): void
    {
        if (! app()->environment('local')) {
            throw new LogicException('DemoStoreSeeder may only run when APP_ENV=local.');
        }

        $connection = DB::connection();
        $host = strtolower((string) $connection->getConfig('host'));
        $database = strtolower((string) $connection->getDatabaseName());
        $isLoopback = in_array($host, ['127.0.0.1', 'localhost', '::1'], true);

        if ($connection->getDriverName() !== 'mysql' || ! $isLoopback || str_contains($database, 'prod')) {
            throw new LogicException('DemoStoreSeeder requires a local MySQL/MariaDB database on loopback and refuses production-like targets.');
        }

    }
}
