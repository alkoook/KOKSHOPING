# حالة إصدار KOKILO — نقطة التوقف

تاريخ التقييم: 2026-12-13. هذه حالة الشيفرة المحلية فقط، وليست موافقة على نشر الإنتاج أو صحة أرصدته. **المرحلة 1b — PARTIAL:** أربعة بنود مكتملة ومتحقَّق منها محلياً، ولوحة الجاهزية جزئية بسبب إعداد خادم لا تصلحه الواجهة؛ الجاهزية الإنتاجية الشاملة ما زالت PARTIAL.

## مكتمل ومتحقق

- فصل `DatabaseSeeder` عن `KokiloAccountingSeeder` المحلي. تُنشئ `CommercialInitializationService` الصلاحيات والمرجعيات ودليل الحسابات والربط الناقص بمعاملة قابلة للإعادة، مع تفويض `Super Admin` ومن دون إنشاء أرصدة أو فترات أو خزائن أو أسعار صرف مفترضة. تثبت اختبارات MariaDB تكرار التشغيل وعدم الكتابة في وضع `--dry-run` وحفظ التخصيصات القائمة.
- أصبح `production:create-super-admin --confirm` ينشئ الدور والمنح القياسية الناقصة قبل إنشاء المدير الأول، دون تشغيل بذور التطوير. يفرض كلمة مرور مخفية ومؤكدة؛ اختُبر المسار والحالات المرفوضة.
- أصبح `production:initialize-accounting` يستخدم الخدمة المشتركة، ويتطلب ممثلاً مخولاً وتأكيداً؛ تفعيل USD خيار مستقل بموافقة صريحة. لا تُمحى منح الأدوار المخصصة أو المرجعيات المعدلة، ويُرفض الدور `Courier` إذا امتلك صلاحيات غير قياسية بدلاً من حذفها صامتاً.
- أُوقِف إنشاء خزينة عهدة جديدة للمندوب في التهيئة المحلية وواجهة المندوب، مع إبقاء الروابط والأرصدة التاريخية ظاهرة ومحفوظة. أُضيفت رسائل تحقق عربية عامة واختبار لرسالة رمز الحساب المكرر. أُصلح ترتيب إفراغ ذاكرة الصلاحيات في ترحيل المنح.

## قائمة المرحلة 1b

- **DONE+VERIFIED — معالج التهيئة:** خمس خطوات عربية RTL تستعمل `CommercialInitializationService` ولا تنشئ عملة وظيفية أو فترة أو رصيداً افتتاحياً دون إدخال وتأكيد صريحين. الإعادة لا تكرر السجلات؛ الحماية مقتصرة على `Super Admin`. الأدلة: `app/Livewire/Admin/Setup/Wizard.php`، `tests/Feature/PhaseOneSetupWizardTest.php`.
- **DONE+VERIFIED — خزائن المتجر:** تفعيل العملة وطريقة النقد/شام كاش/البنك ينشئ أو يربط خزينة المنصة بحساب أستاذ صالح، ويرفض الربط المتضارب وإنشاء خزينة مندوب، دون اختلاق رصيد. البنك هنا خزينة للإعداد، لا وسيلة دفع متجر جديدة. الأدلة: `app/Services/StorefrontTreasurySetupService.php` واختبارات التكرار والتعارض.
- **PARTIAL — لوحة الجاهزية:** تعرض النواقص التقنية/المالية/التجارية وسبب كل نقص والأثر والرابط، وتفصل نشر المنتجات عن منع إتمام الطلب. فُحصت الحالتان الفارغة والمهيأة ومتصفحياً. يظل `APP_KEY` إعداد خادم لا يمكن إصلاحه بأمان من الواجهة؛ رابط العنصر يوجّه إلى المعالج لعرض الحالة لا لتوليد المفتاح. الأدلة: `app/Services/CommercialReadinessService.php`، `app/Livewire/Admin/Setup/Readiness.php`.
- **DONE+VERIFIED — إنشاء/نشر المنتج:** لا يعتمد على تهيئة الحسابات والخزائن، ويظهر المنشور في المتجر؛ فحص إتمام الطلب مستقل ويعرض النواقص بالعربية. سعر المقارنة يقبل الفراغ أو سعراً أدنى؛ شارة الخصم لا تظهر إلا إن تجاوزه سعر البيع. المخطط الحالي يحوي عموداً nullable؛ لا ترحيل جديد. الأدلة: `app/Livewire/Admin/Products/Form.php`، `app/Livewire/Storefront/Checkout.php`، الاختبارات الجديدة.
- **DONE+VERIFIED — النصوص الجديدة:** رسائل المعالج والجاهزية والتحقق الجديدة في `lang/ar/setup.php` و`lang/ar/validation.php`.
- **المرحلة 1 إجمالاً — PARTIAL:** تهيئة التشغيل والنشر المحلي مثبتة؛ لا يمكن إثبات صلاحية بيانات/إعدادات الإنتاج، أو إتمام معاملات فعلية، دون إدخالات وسياسات محاسبية معتمدة وترقية إنتاجية مجرّبة. لا توجد خطوة من المرحلة 2 ضمن هذا التغيير.

## جزئي / غير مثبت

- لم يُجر اختبار ترقية على نسخة مماثلة لقاعدة إنتاج مأهولة، ولا فحص أرصدة حقيقية أو تدقيق محاسب. اختبار التهيئة على MariaDB معزولة لا يثبت جاهزية بيانات الإنتاج.
- فحص الجاهزية عند واجهة `Checkout` العامة؛ استدعاء `StorefrontOrderService` الداخلي الموثوق يبقى خاضعاً لضوابطه الأصلية، وليس بديلاً عن واجهة الطلب العامة.
- لم يُجر اختبار ترقية على نسخة مماثلة لقاعدة إنتاج مأهولة، ولا فحص أرصدة حقيقية أو تدقيق محاسب. اختبار التهيئة على MariaDB معزولة لا يثبت جاهزية بيانات الإنتاج.
- الدليل التشغيلي العربي `docs/operator-guide-ar.md` مختصر وموسوم بحدود الجاهزية؛ لا يغطي بعد جميع الحالات التشغيلية المطلوبة بدليل نهائي مجرّب.

## المتبقي من طلب الإصدار الأصلي

1. اعتماد إعدادات الإنتاج الفعلية وسياساتها، ثم إثبات رحلة الطلب حتى التسليم/التحصيل على بيئة مماثلة للإنتاج؛ اختبار Phase 1b أثبت نشر المنتج ومنع إتمام الطلب غير الجاهز، لا رحلة بيع إنتاجية كاملة.
2. تنفيذ ذمم **شركات التوصيل** وتحصيل COD والتسويات الدورية والخصومات المصرح بها؛ إزالة اعتماد المسار التشغيلي على خزائن المندوب من دون مسح العهد التاريخية، مع مسار مطابقة لها.
3. استكمال/التحقق الشامل من المحاسبة بأزواج USD/SYP الأربعة، ملكية مشتريات المورد، تكلفة المخزون و`COGS`، مردودات/استردادات، مصروفات، إقفال وإعادة تقييم، تسوية التجار والاشتراكات، ومطابقة التقارير بالأستاذ.
4. إتمام فحص العربية في الواجهات والسجلات، مسارات إشعارات Telegram و«نهاية اليوم»، تدفق المتجر والدفع والشحن، الأيقونات والعناوين والأصول البصرية، وتجارب الهاتف/سطح المكتب والثيمات.
5. إقرار خطة ترحيلات توافقية لقاعدة الإنتاج بعد تجميع `schema`، واختبار الترقية والنسخ الاحتياطي والاستعادة والنشر على بيئة مماثلة؛ لا تشغيل نشر تلقائي أو ترحيل إنتاجي في هذه النقطة.

## الملفات والتغييرات

- PHP: `app/Services/CommercialInitializationService.php` (جديد)، `app/Console/Commands/{CreateProductionSuperAdmin,InitializeProductionAccounting}.php`، `app/Livewire/Admin/Couriers/Index.php`، `database/seeders/{DatabaseSeeder,KokiloAccountingSeeder,ReferenceDataSeeder,RolePermissionSeeder}.php`.
- واجهة وترجمة: `resources/views/livewire/admin/couriers/index.blade.php`، `lang/ar/validation.php` (جديد).
- اختبارات: `tests/Feature/{ProductionAccountingInitializationTest,ProductionDeploymentTest,StandardChartSetupTest,DeliveryOperationsTest}.php`، `tests/Browser/courier-setup.spec.js` (جديد).
- توثيق: `docs/production-update.md`، `docs/operator-guide-ar.md` (جديد)، وهذا الملف.
- ترحيلات: عُدّل `database/migrations/2026_12_12_061148_grant_delivery_operations_permissions.php` لإفراغ ذاكرة صلاحيات Spatie بعد إنشاء الصلاحيات وقبل منحها. **لا ترحيل جديد**؛ التعديل لا يعيد تنفيذ ترحيل سبق تطبيقه، ولذلك تحتاج بيئات الإنتاج إلى مراجعة توافقية مستقلة قبل الترقية.

### ملفات Phase 1b الحالية

- خدمات ومكونات: `app/Services/{CommercialReadinessService,StorefrontTreasurySetupService}.php`، `app/Livewire/Admin/Setup/{Wizard,Readiness}.php`، `app/Livewire/Admin/Products/Form.php`، `app/Livewire/Storefront/Checkout.php`.
- واجهة ومسارات وترجمة: `resources/views/livewire/admin/setup/{wizard,readiness}.blade.php`، `resources/views/livewire/storefront/checkout.blade.php`، `resources/views/layouts/app.blade.php`، `routes/web.php`، `lang/ar/{setup,validation}.php`.
- اختبارات: `tests/Feature/PhaseOneSetupWizardTest.php`، `tests/Feature/ShippingCheckoutTest.php`، `tests/Browser/phase-one-setup.spec.js`؛ وهذا الملف. **لا ترحيلات جديدة أو معدلة في Phase 1b.** يبقى `AGENTS.md` المعدّل مسبقاً خارج commit.

## التحقق

- اختبارات Phase 1b المركزة على MariaDB المعزولة `kokilo_release_test_20261213`: **31 ناجحاً، 183 assertion، بلا تحذيرات** (`PhaseOneSetupWizardTest`, `ShippingCheckoutTest`, `GuestCheckoutTest`).
- التشغيل الكامل على الشيفرة النهائية نفسها، MariaDB المعزولة: **363/363 ناجحاً، 2354 assertion، 5 تحذيرات، بلا إخفاق**. سبب التحذيرات الخمسة واحد: استيراد `use DomainException;` غير المؤثر في خمسة ملفات اختبارات قديمة: `AccountingFoundationHardeningTest.php:18`، `PurchaseInvoiceAccountingIntegrationTest.php:29`، `SalesInvoiceAccountingIntegrationTest.php:25`، `StandardChartSetupTest.php:16`، `StorefrontAdvanceApplicationTest.php:31`. لا تنشأ من تغييرات Phase 1b، ولم تُعدّل هذه الملفات خارج النطاق.
- `npm run build`: ناجح؛ تحذير تحسين خط اختياري `fontaine` غير مثبت، من دون فشل البناء. اختبار متصفح معزول `phase-one-setup.spec.js`: ناجح على 390px و1440px بالوضعين الفاتح والداكن، مع تفاعل معالج التهيئة وفحص RTL/عدم فيض أفقي. `vendor/bin/pint --dirty --format agent` و`git diff --check`: ناجحان. لم تُرسل إشعارات خارجية أو تُلمس قاعدة التطبيق/الإنتاج.

## قرارات وعوائق مفتوحة

- اعتماد العملة الوظيفية، الفترات، الأرصدة الافتتاحية، أسعار الصرف، الضريبة، ملكية بضائع المورد، سياسة رد الشحن ومخصصات شركات التوصيل يتطلب موافقة تشغيلية/محاسبية؛ لا يجوز اختلاق قيم لها.
- أرصدة عهد المندوب التاريخية لا تُحوّل تلقائياً إلى ذمم شركة توصيل ولا تُشطب؛ يلزم مسار مطابقة مصرح به وقابل للتدقيق.
- تجميع ترحيلات `schema` السابق يجعل سجل إنتاج قائم غير مكافئ لتركيب جديد. يلزم نسخة احتياطية قابلة للاستعادة وخطة `forward-only` ومراجعة بيانات قبل أي `migrate` إنتاجي؛ راجع `docs/production-update.md`.
