# تثبيت السلامة المالية والمخزون — المرحلة الأولى

## حدود العمل

- محلي فقط، على الفرع `feature/royal-burgundy-grand-master`، الأساس وHEAD: `1e71e67d48d948d695e66af9abbe30d2e2a6f4f6`. محفوظة جميع التغييرات السابقة. لا اتصال بالإنتاج ولا تعديل Excel الشحن أو الطباعة، ولا commit أو push أو نشر.
- أُخذت ملاحظات الملف المرفق كادعاءات اختبارية. كانت نتائجه على SQLite؛ نتائجنا أدناه على MariaDB 10.11.16 المؤقتة فقط، 127.0.0.1:23316.
- قاعدة المرحلة الجديدة `kokilo_final_test_f9eec598`، حساب مقيد `kpa_f9eec598`. قاعدة تزامن مستقلة `kokilo_final_test_aa2d79bf`، حساب `kpc_aa2d79bf`. مفاتيح الاتصال في ملفات مؤقتة خاصة خارج Git. جرى التحقق من datadir المؤقت، وقاعدة فعالة، وDB_URL فارغ، وعدم وجود config cache. هجرات عادية على قواعد فارغة؛ لا migrate:fresh أو db:wipe.

## نقاط تحقق مكتملة

1. المرفق دون تعديل: 18 اختباراً؛ 16 إخفاق توقع وخطآن بسبب افتقاد صلاحية orders.update في تجهيز تسليم قديم. الآثار: `storage/app/phase1-baseline.xml` و`.log` (مهملة في Git).
2. المخزون والتسليم: **23 ناجحاً / 143 تأكيداً**. سيناريو بيع المتاح 2 ثم تنفيذ حجز 8 من مخزون 10: **1 / 7**؛ الكمية والحجز وقيمة وكمية FIFO النهائية صفر.
3. ShamCash والتخصيص والاسترداد: **18 / 110**. لا يعتمد التحويل المكرر؛ تعود المحاولة المكررة للعملية نفسها؛ الاسترداد يغلق المقدم ويُربط بأصله دون تعديل القيد الأصلي.
4. المرفق والباقات والعروض: **31 / 80**. توقعات المرفق محفوظة؛ جُهّزت محافظ ShamCash فعلية وحساب استقبال اصطناعي. اختبارا مزامنة الدفع ومنع إلغاء التسليم يستخدمان تسليماً تاريخياً غير مدفوع؛ السلوك الجديد للتسليم يُختبر منفصلاً.
5. التقارير والتسويات والمرتجعات: التشغيل الأول **31 ناجحاً من 33 / 235 تأكيداً**، وتعثر تجهيز اختبارين لإنشاء Old SYP جديدة. بعد تجهيز المستند القديم قبل الترحيل، واختبار رفض الإيداع الجديد بالوحدة القديمة: **23 / 174** للملفين المتأثرين. اختبار التقرير التاريخي أُعيد بناؤه بدفعات وتخصيصات مالية فعلية بدلاً من Payment منفردة باتجاه receipt غير المستخدم في المسار المالي الحالي؛ بقيت توقعات 30 دولاراً دون تغيير.
6. أمر التدقيق القرائي: **3 / 12**. جرى التقاط استعلاماته للتأكد من عدم وجود INSERT/UPDATE/DELETE/DDL، واختبار منع الإشعارات، والصلاحيات، وحصر تفاصيل JSON وعدم كشف بريد المستخدم.
7. تزامن حقيقي: عمليتا PHP مستقلتان مع حاجز بدء مشترك، MariaDB وأقفال صفوف؛ **1 اختبار / 28 تأكيداً**. بيعان يتنافسان على المتاح، حجز مقابل بيع، تنفيذ حجز مقابل بيع متاح، اعتمادا مرجع واحد، واستردادا مقدم واحد. هذا التشغيل لا يثبت بعد تزامن الترحيل المالي الكامل وFIFO أو تسليم الطلب نفسه؛ التوسعة قيد التنفيذ.

## أسباب وتصحيحات

- صرف المخزون كان يقارن الناتج بالصفر، لا بالمحجوز. أصبح الصرف والنقل يحميان المحجوز تحت القفل، مع رفض كميات الحجز غير الموجبة ومفاتيح التنفيذ المتعارضة. حماية حذف المنتجات والخيارات وتعطيل التتبع تشمل الأرصدة والحجوزات والمراجع التاريخية.
- اعتماد ShamCash كان يحمي مفتاح الطلب فقط. أضيف سجل فريد للمراجع **بعد الاعتماد**، بنطاق حساب الاستقبال المهيأ، مع المحافظة على حالة الأحرف والرموز الداخلية؛ التطبيع يزيل الفراغ المحيط فقط. النطاق مشتق من وجهة الاستقبال المهيأة؛ يجب إبقاؤها هوية حساب ثابتة وعدم تغيير صياغتها لإعادة استخدام مرجع. المراجع التاريخية المعتمدة بلا سجل نطاق تحجب المطابقة للاحتياط وتحتاج مراجعة مستقلة، ولا تُعاد كتابتها.
- رد المقدم كان يترك SettlementPayment متاحة. أصبح ربط الاسترداد فريداً، وتصفير المتاح الوظيفي والأصلي وتغيير حالة التسوية إلى refunded ضمن معاملة واحدة مع حركة الخزينة.
- الربط الرقابي كان قابلاً للتغيير بعد الاستخدام. يُرفض تبديل الحساب المستخدم بقيود، ويُرفض تشارك خزينة مع غرض رقابي. الإيداع والسحب العامان لا يسويان حساباً رقابياً؛ الاستثناءات تخص مستندات المرتجع والمقدم وشركة التوصيل الموثقة.
- طريقة الدفع لم تُطابق نوع الخزينة في الخدمة. أضيف التحقق للصندوق/البنك/المحفظة/عهدة المندوب، مع الحفاظ على ملكية الأموال والتحقق المحاسبي الموجود.
- دفعة الفاتورة المرتبطة لم تزامن حالة الطلب. أصبحت المزامنة ضمن المعاملة، وكذلك تخصيص المقدم. إلغاء فاتورة تسليم خارج المرتجع ممنوع.
- التقرير كان يبحث اتجاه receipt/disbursement بينما PaymentService يسجل incoming/outgoing، وكان يجمع مبالغ خزائن قد تختلف عملتها. مصدر المقبوض الآن تخصيص المستند، مع الفصل عن إيراد الخزينة وإضافة تحصيل الشركة. الأرصدة التاريخية تُجمع من الحركات حتى القطع، وتُطبع مبالغ SYP القديمة بالتناسب الثابت الموجود في المشروع.
- الباقة ذات السعر الأعلى كانت تعرض إجمالي المكونات وتولد خصماً سالباً. يُحفظ سعر الباقة الفعلي وتوزيعه مع أسعار سطر صالحة وخصم غير سالب ومعالجة فرق التقريب؛ لا تغيير لتكلفة FIFO. الباقات غير المتاحة تُزال مع تنبيه، وجميع مكوناتها يجب أن تكون قابلة للبيع. مجموعات العروض المتداخلة لا تستخدم الوحدة مرتين، بأولوية ثم أكبر خصم ثم معرّف ثابت.

## الهجرة والتاريخ

- هجرة إضافية: `2027_01_01_121634_add_verified_external_payment_claims_and_advance_refund_links.php`. تنشئ سجلاً جديداً فارغاً بمفتاح فريد؛ تضيف رابط استرداد nullable وفريداً، لذلك لا تصطدم بتكرارات السجلات القديمة ولا تعيد تصنيفها تلقائياً. down يرفض إزالة الحماية المالية تلقائياً؛ يلزم إجراء أمامي مُراجع.
- يلزم قبل أي نشر معتمد: نسخة احتياطية قابلة للاستعادة، فحص المراجع المعتمدة المكررة والمقدمات المرتجعة غير المقفلة وروابط الحسابات الحالية، ثم خطة تصحيح بمستندات مستقلة لكل اختلاف. نجاح البيانات الاصطناعية لا يثبت صحة الإنتاج.
- تشغيل مستقبلي، بعد موافقة مستقلة على الوصول للإنتاج، وبمستخدم نشط لديه reports.view وaudit.view:

```bash
/usr/bin/php artisan kokilo:audit-integrity --actor=<AUTHORIZED_USER_ID>
/usr/bin/php artisan kokilo:audit-integrity --actor=<AUTHORIZED_USER_ID> --json --limit=500
```

الأمر لا يصلح شيئاً؛ يصنف الاختلاف المؤكد والمراجعة اليدوية، ولا يخرج أسماء أو هواتف أو مراجع تحويل خام. خروج 1 يعني اختلافاً مؤكداً. التفصيل محدود مع استمرار العد الكامل.

## ما لم يكتمل بعد

- اكتملت توسعة التزامن: **1 / 72**، شملت عمليات واتصالات مستقلة، ترحيل بيعين يتنافسان على المتاح، FIFO، وتسليم الطلب نفسه مرتين، ودفعتين مختلفتين تتنافسان على المتبقي، وإعادة طلب الدفع نفسه، وتخصيص مقدم مقابل استرداده. الأستاذ المخزني صفر مع استنفاد المخزون، والخزينة 200 USD مقابل 160 للطلب و40 للبيع المباشر، والقيود متوازنة. لم يُعدل قيد المقدم الأصلي.
- الاختبار المستهدف النهائي للتدقيق والتقارير: **16 / 98**. Pint نجح، وفحص نحو **94 ملف PHP: صفر أخطاء**. Vite نجح مع التحذير الاختياري المعروف عن Fontaine. تدقيق Composer التشغيلي المقفل: **صفر تنبيهات**؛ validate --strict يحذر من قيود الإصدارات الدقيقة، فلا يعد فحصاً نظيفاً دون تحذيرات.
- المجموعة الكاملة جارية حالياً، آثارها `storage/app/phase1-full.xml` و`.log`؛ لا تُعد ناجحة حتى اكتمالها. اختبار المتصفح جارٍ على قاعدة workflow الاصطناعية بعد التحقق من الهوية وتطبيق الهجرة الإضافية عليها فقط.
- كشف diff --check فراغات نهائية في أسطر Blade التي حُذفت منها قوائم Old/New سابقاً؛ يلزم تنظيف هذه الأسطر ثم إعادة الفحص.
- جميع نتائج هذه الوثيقة مرحلية؛ **غير جاهز للنشر** حتى إغلاق هذه الفجوات. لا توجد commits لهذه المرحلة.


## نقطة استئناف 2027-01-02 — تحقق المجموعات المستهدفة

- مجموعة جميع ملفات الاختبارات التي فشلت في التشغيل السابق: **161/161 ناجحاً، 961 assertion** على MariaDB 10.11.16. تشمل تقارير الفترات، التحصيل، الدفع، الخصومات والمرتجعات، SYP التاريخية، الواجهات، وملفات الوحدة التي تهيئ SQLite بنفسها.
- مجموعة التدقيق والانحدار والتسليم: **50/50 ناجحاً، 212 assertion**؛ تتضمن IntegrityAuditCommandTest وDotAuditRegressionTest واختبارات البيع الآلي والتسوية.
- التزامن الحقيقي على قاعدة منفصلة ومستخدم مقيد: **1/1، 72 assertion**، بواسطة عمال PHP مستقلين واتصالات MariaDB مختلفة.
- Playwright المالي نجح **1/1** على workflow اصطناعي بعد ضبط جلسات معاينة ملفية مستمرة. تحقق من الطلبات الثلاثة، الفاتورة والتحصيل المفرد والجماعي، تطابق الذمم، توازن القيود، وعدم تغير النقد عند تسليم التحصيل لشركة التوصيل. حفظ لقطتي سطح المكتب والهاتف تحت storage/app/browser-proof/phase1/.
- توقفت محاولة إعادة الاختبارات الأولى لأن خادم MariaDB المؤقت لم يكن يعمل؛ أُعيد تشغيل نفس datadir المعزول. محاولة ثانية كشفت أن الحساب المقيد معرف بـ localhost، لذلك أُعيد التشغيل دون skip-name-resolve. لا تغيير منح أو بيانات مالية قائمة.
- تصحيح whitespace في ملفات Blade فقط جعل git diff --check بلا أخطاء؛ تبقى تحذيرات Git المعتادة عن تحويل CRLF/LF.
- إعادة المجموعة الكاملة بعد التصحيحات قيد التنفيذ؛ نتيجتها النهائية لم تُسجل بعد. لا تستخدم نتيجة التشغيل السابق (700/669) كاعتماد نهائي.

## الإغلاق والتحقق النهائي — 2027-01-02

- الإعادة الكاملة بعد الإصلاحات: **700/700 ناجحاً، 4481 assertion، صفر فشل وصفر أخطاء**، في 253.13 ثانية على قاعدة الاختبار MariaDB المعزولة `kokilo_final_test_f9eec598`. تشمل QuickDemoSeederTest.
- المجموعات المستهدفة: **161/161 و961 assertion** للملفات الفاشلة السابقة؛ **50/50 و212 assertion** للتدقيق والانحدار والتسليم؛ تزامن مستقل **1/1 و72 assertion**.
- Playwright المالي الفعلي: **1/1 ناجح** على `http://127.0.0.1:18124`، مع حساب وبيانات اصطناعية. التقط سطح المكتب والهاتف في `storage/app/browser-proof/phase1/`. احتفظ بخادم المعاينة على المنفذ 18124.
- Pint اكتمل ونسّق 8 ملفات اختبار PHP. بعده اجتازت **103 ملفات PHP معدلة/مضافة** فحص `php -l` دون أخطاء.
- Vite build ناجح. التحذير الوحيد اختياري: الحزمة `fontaine` غير مثبتة لتحسين احتياط الخطوط، ولا يمنع البناء.
- `composer audit --locked --no-dev`: **لا تنبيهات أمنية**. `git diff --check`: ناجح بلا whitespace errors؛ Git يطبع فقط تحذيرات CRLF/LF الموجودة على ملفات Blade/docs.
- لم تتغير ملفات Excel/الشحن أو الطباعة الحرارية. لا اتصال أو تعديل إنتاجي، ولا commit أو push أو نشر.
- الهجرة الإضافية الوحيدة لهذا النطاق هي `2027_01_01_121634_add_verified_external_payment_claims_and_advance_refund_links.php`، مطبقة في قواعد محلية معزولة فقط. لا تعالج تاريخياً مراجع التحويل القديمة ولا تفك القيود تلقائياً؛ يلزم فحص تكراراتها ومقدمات المرتجع وروابط الحسابات قبل نشر مستقبلي، ثم اعتماد خطة معالجة مستقلة.
- نتيجة التدقيق الحالية synthetic فقط؛ لا تثبت صحة أي سجل إنتاجي. أمر `kokilo:audit-integrity` قراءة فقط ولا يجوز تشغيله على الإنتاج إلا بعد موافقة صريحة.
- التقييم: **Phase 1 مكتملة محلياً للاختبارات الاصطناعية، غير معتمدة للنشر الإنتاجي** حتى مراجعة نتائج تدقيق تاريخ الإنتاج، preflight لتكرارات المرجع، أخذ نسخة قابلة للاستعادة، ومراجعة خطة نشر الهجرة والرجوع من مالك النظام.

## مراجعة ما قبل الإصدار — 2027-01-02

### حالة الشجرة وتصنيف الفرق

- الفرع `feature/royal-burgundy-grand-master`، HEAD `1e71e67d48d948d695e66af9abbe30d2e2a6f4f6`. لا توجد تغييرات staged. الفرق يحتوي **110 مسارات**: 85 معدلاً و25 جديداً.
- نتيجة التشغيل النهائية موجودة في `storage/app/phase1-final-full.log` (**700/700، 4481 assertion**). `storage/app/phase1-full.log` أقدم ويفشل (**669/700، 12 فشل و19 خطأ**)؛ لا تخلط الملفين ولا تحذف سجل الفشل القديم من الأدلة.
- التصنيف: 53 ملف PHP للتطبيق، 33 ملف اختبار، هجرة واحدة، 4 وثائق، 15 ملف واجهة/لغة، ملفا Composer، وملفا seeder. لا توجد ملفات build أو screenshots أو سجلات اختبار ضمن الفرق؛ الأدلة المحلية تحت `storage/app` غير متتبعة.
- لا يظهر في الملفات المعدلة كود تشخيص مؤقت صريح (`dd`, `dump`, `var_dump`, `ray`, `xdebug_break`) أو `.env`/مفتاح/كلمة مرور مضافة. لم يُعثر على تغييرات Excel أو الطباعة الحرارية.
- لا توجد دلالة على إضعاف مالي للاختبارات. مراجعة أسطر التأكيد المعدلة أظهرت تغيير توقع التسليم من غير مدفوع إلى مدفوع مع إضافة تأكيد قبض شركة التوصيل والذمة، وتأكيداً مباشراً لرصيد الذمم والصندوق. التغييرات الأخرى تستبدل رسائل/نصوص واجهة أو تحديثات تتوافق مع منع Old SYP الجديد. لا توجد إزالة لتأكيد مالي قائم دون بديل ظاهر.
- **المجموعة المقترحة لفرع Phase 1 فقط** هي الملفات المدرجة في manifest أدناه، بما فيها `app/Providers/AppServiceProvider.php` و`tests/Feature/MasterRouteIsolationTest.php` المطلوبان لاختبار حراسة هوية التثبيت وعزل المسارات. تُستبعد `composer.json` و`composer.lock` لإصدار الأمان المستقل، ووثائق Grand Master/سير العمل غير التابعة لـ Phase 1. لا يوجد commit في هذه المرحلة.

### الهجرة والبيانات التاريخية

- الهجرة الإضافية `2027_01_01_121634_add_verified_external_payment_claims_and_advance_refund_links.php` لا تعدّل صفوفاً قائمة: تنشئ جدول مطالبات مراجع التحويل فارغاً، ثم تضيف FK nullable وفريداً على `payments.refunded_settlement_payment_id`. القيود `RESTRICT` تحفظ مراجع المستندات. لا توجد إعادة كتابة لهجرات تاريخية، ولا backfill آلي للمراجع أو المرتجعات السابقة.
- لذلك لا تثبت الهجرة خلو البيانات التاريخية من التكرار، ولا تربط المرتجعات القديمة بأصولها. كود الخدمة يرفض مرجع ShamCash قديم مطابقاً قبل الاعتماد، لكن السجلات السابقة تبقى بلا claim وتحتاج مراجعة مستقلة. لا يجوز حل التكرارات أو ربط المرتجعات آلياً.
- MariaDB ينفذ DDL مع احتمال commit ضمني؛ إنشاء الجدول وإضافة العمود ليسا عملية ذرية واحدة. إذا فشلت المرحلة الثانية بعد إنشاء الجدول، يجب إبقاء التطبيق في الصيانة وفحص `information_schema` وسجل `migrations` قبل إعادة المحاولة. لا تشغّل الهجرة مرة أخرى عميانياً.
- إضافة FK/index على جدول `payments` قد تتطلب قفلاً/إعادة بناء بحسب حجم الجدول وإصدار MariaDB وخيارات online DDL. زمن القفل غير مثبت على بيانات الإنتاج؛ يلزم تقديره من schema وحجم فعلي لدى المشغل، وفي نافذة صيانة.
- `down()` يتعمد رفض الإزالة لأنه قد يمحو حواجز مالية. الرجوع الآمن هو إصدار التطبيق السابق مع ترك البنية الإضافية كما هي؛ لا rollback آلي للهجرة ولا استعادة قاعدة أقدم فوق معاملات أحدث.

### نتيجة فحص أداة التدقيق وحدود الإثبات

- التنفيذ يحتوي استعلامات لكل فئات المخزون وFIFO والدفاتر والخزائن والمراجع والذمم والفواتير والتسليم والحسابات الرقابية، ويستخدم مسحاً محدود التفاصيل مع عدّ كامل. الاختبار يثبت القراءة فقط (لا DML ولا إشعار)، ويفرض تفويض المستخدم، ويكشف مثالاً اصطناعياً لمخزون وخزينة دون تعديلهما.
- **فجوة إصدار مؤكدة:** الاختبارات لا تزرع وتتحقق من كل فئة تشخيص منفردة؛ لذلك نجاح المجموعة لا يثبت سلوك كل استعلام عند وجود تعارض ممثل. يلزم قبل الاعتماد اختبار اصطناعي محدد لكل فئة حساسة، خصوصاً قيد غير متوازن، FIFO، ذمم/تخصيصات، دفعة مقدم مرتجعة، فاتورة تسليم مفقودة/مكررة، وتعارض الحساب الرقابي.
- **عدم تطابق نطاق ShamCash:** منع الاعتماد الجديد يستخدم `account_scope` المشتق من وجهة الاستلام، بينما تدقيق المراجع التاريخية يجمع بحسب حساب الخزينة الداخلية. قد لا يبيّن التدقيق تكراراً تاريخياً عبر خزينتين داخليتين إذا كانت وجهة الاستلام الخارجية واحدة. كما أن الوجهة التاريخية لا تُحفظ كسnapshot. يجب اعتماد تعريف النطاق ومطابقة الاستعلام قبل الاعتماد؛ فحص ما قبل النشر أدناه يجمع تحفظياً حسب المرجع المطبع عبر جميع الخزائن ولا يطبع المرجع نفسه.
- فحص الحجز يقارن المجاميع المحجوزة بمجاميع بنود الطلبات النشطة ويصنف فرقها للمراجعة؛ لا يمكن إثبات مالك كل وحدة حجز منفردة من المخطط الحالي. لا تعرض المخرجات أسماء/هواتف/مراجع تحويل.

### أوامر preflight للقراءة فقط — لم تُنفذ على الإنتاج

نفّذها المشغل المخوّل بعد موافقة مستقلة، بحساب قاعدة البيانات المقصود فقط. `-p` يطلب كلمة المرور تفاعلياً؛ لا تضعها في الأمر أو السجل. لا تستخدم `source .env` ولا تطبع محتواه.

```bash
mysql --host=localhost --user='<DB_USER>' -p --database='<DB_NAME>' --batch --raw -e "SELECT DATABASE() AS selected_database, VERSION() AS mariadb_version, CURRENT_USER() AS authenticated_account;"
mysql --host=localhost --user='<DB_USER>' -p --database='<DB_NAME>' --batch --raw -e "SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('payment_attempts','payments','settlement_payments','orders','migrations') ORDER BY table_name;"
```

يجب أن تطابق نتيجة قاعدة البيانات الهوية المقصودة، وأن توجد الجداول المتوقعة. بعد ذلك افحص تكرارات ShamCash التاريخية دون طباعة المراجع:

```sql
SELECT MIN(attempts.id) AS representative_attempt_id,
       COUNT(*) AS approved_rows,
       COUNT(*) - 1 AS extra_approvals,
       COUNT(DISTINCT settlements.treasury_account_id) AS internal_treasury_scopes
FROM payment_attempts AS attempts
JOIN payments ON payments.idempotency_key = attempts.idempotency_key
JOIN settlement_payments AS settlements ON settlements.id = payments.settlement_payment_id
WHERE attempts.status = 'verified'
  AND attempts.method = 'sham_cash'
  AND NULLIF(TRIM(attempts.reference), '') IS NOT NULL
GROUP BY BINARY TRIM(attempts.reference)
HAVING COUNT(*) > 1;
```

وافحص مرتجعات المقدم التي لم تُربط بسندها الأصلي، دون تعديلها:

```sql
SELECT refunds.id AS refund_payment_id, refunds.payable_id AS order_id,
       refunds.amount, orders.payment_status
FROM payments AS refunds
JOIN orders ON orders.id = refunds.payable_id
WHERE refunds.direction = 'outgoing'
  AND refunds.method = 'sham_cash'
  AND refunds.payable_type = '<ORDER_MORPH_TYPE>'
  AND orders.payment_status = 'refunded'
ORDER BY refunds.id;
```

استبدل `<ORDER_MORPH_TYPE>` بالقيمة التي يعيدها `Order::getMorphClass()` في الإصدار المراد نشره؛ الاستعلام الأول للمرجعية والتحويلات القديمة قبل الهجرة. بعد تطبيق الهجرة فقط، شغّل الفحص التالي:

```sql
SELECT refunds.id AS refund_payment_id, settlements.id AS original_settlement_id,
       settlements.status, settlements.unapplied_amount,
       settlements.unapplied_functional_amount
FROM payments AS refunds
JOIN settlement_payments AS settlements
  ON settlements.id = refunds.refunded_settlement_payment_id
WHERE settlements.status <> 'refunded'
   OR settlements.unapplied_amount <> 0
   OR settlements.unapplied_functional_amount <> 0
ORDER BY refunds.id;
```

لا تعرض نتائج حساسة في تذكرة عامة. كل نتيجة غير صفرية توقف التفعيل إلى أن يعتمد المحاسب خطة معالجة لكل سجل؛ لا حذف ولا تحديث مباشر.

### خطة نشر واستعادة مستقبلية

1. هذا الفرع ليس موافقة نشر. وثيقة `docs/production-update.md` الحالية توثق **تعليقاً قائماً** بسبب اختلاف سجل الهجرات الإنتاجي عن fresh install ودمج/تغيير هجرات تاريخية، كما توثق فرع نشر مختلفاً عن الفرع الحالي. لا تنفذ سكربت النشر أو هذه الهجرة قبل تسوية المانعين بإصدار forward-only واختيار commit/branch نشر صريح ومراجعة مالك النظام؛ نجاح MariaDB الاصطناعي لا يثبت ترقية الإنتاج.
2. بعد موافقة مستقلة: جهّز release artifact مفصولاً عن تغييرات Grand Master والثيم وإصلاح Composer؛ تحقق من commit وmanifest، توافق PHP وComposer، هوية DB الفعلية، `migrate:status`، ونتائج SQL أعلاه. جرّب زمن DDL على نسخة بنيوية غير إنتاجية خالية من بيانات العملاء، مع فشل آمن.
3. أوقف الكتابة بوضع الصيانة، أنشئ dump جديداً خارج `public_html` بمطالبة كلمة مرور تفاعلية، وخذ نسخة storage والملفات الخاصة وبيانات commit/artifact. لا تعتبر الملف قابلاً للاستعادة قبل استعادته فعلياً على MariaDB معزولة والتحقق من الجداول والقيود وعدد السجلات ومطابقة checksum.
4. انشر التطبيق المتوافق والهجرة في نافذة واحدة. نفّذ فقط بعد اعتماد migration compatibility: `php artisan migrate --force --no-interaction`، ثم فحوص الجاهزية ومراجعة الأرصدة/التخصيصات/التوازنات بأدوات قراءة فقط؛ أبق الصيانة مفعّلة عند أي فشل. لا تشغّل seeders.
5. إذا فشل التطبيق بعد الهجرة، أعد إصدار التطبيق السابق واترك الأعمدة والجدول الإضافيين دون حذف. لا تسترجع dump قديماً تلقائياً؛ استعادة DB قرار مستقل بعد إيقاف الكتابة، حساب أثر فقد المعاملات اللاحقة، وموافقة مالك النظام والمحاسب. أعد الفتح بعد تحقق تسجيل الدخول والبيع والدفع والمخزون والتقارير والسجلات.

### بوابة الإصدار

- **مانع نشر مؤكد:** اختلاف/تعليق توافق سجل هجرات الإنتاج الموثق في `docs/production-update.md` لم يُحل محلياً ولا يجوز تجاوزُه بهذه الهجرة.
- **تغطية التشخيص:** اكتملت تغطية الفئات الممكنة اصطناعياً في MariaDB وفق checkpoint أدناه. لا يمكن إنشاء فاتورتين مرتبطتين بالطلب نفسه لاختبار finding إيجابي لأن قيد قاعدة البيانات `sales_invoices.order_id UNIQUE` يمنع الحالة؛ اختُبر رفض التكرار وعدم ظهور finding كاذب.
- **يتطلب قرار المالك والمحاسب:** نتيجة preflight التاريخية الفعلية، خطة التعامل مع كل duplicate/refund غير مربوط، توقيت قفل جدول `payments`، وقبول خطة إصدار/استعادة. هذه الأوامر لم تُنفذ على الإنتاج.
- **التوصية:** الإصدار صالح كدليل محلي واختبارات اصطناعية فقط؛ **لا يوصى بنشره الآن**. لا توجد ملفات مستبعدة staged ولا commit؛ تفصل الملفات المقترحة للـ Phase 1 عن قائمة الاستبعاد أعلاه قبل إنشاء commit معتمد.

### Checkpoint — توحيد نطاق ShamCash في AuditIntegrity

- أعيد تجميع المطالبات المعتمدة حسب `provider + account_scope + normalized reference`، مع تطبيع مرجع المحاولة عبر `StorefrontPaymentService::normalizedReference()`؛ أضيفت `receivingDestinationScope()` لتكون صيغة hash للوجهة واحدة في مسار الاعتماد.
- المراجع المعتمدة القديمة بلا claim لا تحتوي لقطة موثوقة للوجهة؛ تجمع بعد التطبيع كمراجعة يدوية محافظة، ولا تُنسب إلى خزينة داخلية. هذا يحافظ على منع التكرار التاريخي الموجود في خدمة الاعتماد دون ادعاء معرفة نطاق سابق غير مخزن.
- اختبار إيجابي: مرجع قديم واحد عبر خزانتين داخليتين مختلفتين على وجهة مشتركة يظهر كمراجعة يدوية. اختبار سلبي: المرجع نفسه ضمن نطاقي وجهة مختلفين لا يظهر كتكرار.
- تحقق MariaDB المعزول: `kokilo_final_test_f9eec598` على MariaDB `10.11.16`، المنفذ `23316`، datadir مؤقت `kokilo-dual-*`، وحساب مؤقت محدود بهذه القاعدة فقط. الأمر: `php artisan test --compact tests/Feature/IntegrityAuditCommandTest.php tests/Feature/FinancialStabilizationPaymentTest.php` — **6 اختبارات ناجحة، 27 assertion، صفر فشل/أخطاء**. حُذف حساب الاختبار المؤقت بعد التنفيذ.
- لم تُشغّل المجموعة الكاملة حسب الطلب. لا اتصال أو تغيير إنتاجي، ولا commit أو push أو deploy.

### Checkpoint — تغطية فئات AuditIntegrity

- طابقت الاختبارات فحوص الأمر مع قائمة Phase 1. أضيفت بيانات اصطناعية لاختبار كمية وقيمة FIFO، مطابقة قيمة المخزون مع الأستاذ، قيود غير متوازنة، رصيد الخزينة مقابل الحركات ورصيدها الوظيفي مقابل الأستاذ، ربط حساب الخزينة بحساب رقابي أو غرض مالي، ومراجع الحجوزات المحذوفة.
- غُطيت حالات المراجعة اليدوية: مخزون بلا تقييم، فرق الحجز عن الطلبات، فاتورة بلا ذمة، واسترداد تاريخي غير مربوط. وغُطيت الحالات المؤكدة: رصيد ذمة خارج أصلها، مقدم مسترد لا يزال قابلاً للتخصيص، إسقاط الفاتورة والذمة، فرق المقبوض والتخصيصات، طلب مسلم بلا فاتورة، واختلاف حالة دفع الطلب والفاتورة.
- تغطية ShamCash من checkpoint السابق باقية: تكرار مرجع تاريخي عبر خزائن مختلفة يُصنف مراجعة يدوية؛ المرجع نفسه في نطاقي وجهة مختلفين لا يُصنف تكراراً. أما duplicate invoices الإيجابي فممنوع بقيد unique الحالي، واختُبر رفض إنشاء الفاتورة الثانية.
- اختبارات التقرير تثبت عدم وجود أوامر كتابة أثناء التدقيق، وعدم إرسال إشعارات، وعدم تضمين بريد العميل في JSON. الحالات التي تحتاج مراجعة تبقى `review`، والمخالفات المثبتة `confirmed`.
- MariaDB المعزولة `kokilo_final_test_f9eec598`، الإصدار `10.11.16`، المنفذ `23316`، والحساب المستخدم محدود بهذه القاعدة وحُذف بعد الاختبار. الأمر: `php artisan test --compact tests/Feature/IntegrityAuditCommandTest.php` — **7 اختبارات، 65 assertion، صفر فشل/أخطاء**. Pint نجح؛ لا حاجة لإعادة اختبارات أخرى.
- لم يظهر عيب إضافي في تنفيذ التشخيص أثناء الاختبارات. لم تُشغّل المجموعة الكاملة، ولم يُتصل بالإنتاج أو يُنفذ commit أو push أو deploy.

### Checkpoint — تحقق التثبيتين المحليين، 2027-01-02

- راجعت `KOKILO_INSTALLATION` و`config/kokshoping.php` و`config/database.php` وتهيئة الجلسة/الذاكرة/الطابور/الملفات، `IndependentInstallationGuard` و`EnsureMasterInstallation` و`AppServiceProvider` ومسارات Master واختبارات العزل. لكل تثبيت اتصال `mysql` افتراضي واحد من بيئته المستقلة؛ ليست هناك وصلة تشغيل مشتركة أو تبديل قاعدة وقت الطلب. فرع Master يثبت قاعدة/مستخدم/جلسة متوقعين عند الطلب، والمسارات لا تسجل واجهات الفرع عند هوية Master.
- تحقق MariaDB 10.11.16 المؤقت على `127.0.0.1:23316` من القاعدتين الاصطناعيتين `kokilo_isolation_one` و`kokilo_isolation_two`: لكل مستخدم منح على قاعدته فقط، ومحاولة `SHOW TABLES` على الأخرى رُفضت بـ 1044 في الاتجاهين. لا اتصال بقاعدة `.env` الافتراضية أو إنتاج.
- طُبقت الهجرة الإضافية `2027_01_01_121634_add_verified_external_payment_claims_and_advance_refund_links` منفردة على القاعدتين الاصطناعيتين، بعد إثبات غيابها، وكلتاهما سجلتا الهجرة وأنشأتا الجدول والعمود المطلوبين. لم تلمس سجلات مالية أو بيانات إنتاج؛ فحص توافق هذا التغيير لا يثبت توافق سجل ترحيلات Branch 1 التاريخي.
- اختبارات العزل المستهدفة على MariaDB: `MasterRouteIsolationTest.php` و`IndependentEntryPointTest.php` و`IndependentDeploymentGuardTest.php` — **42 ناجحة، 73 assertion، صفر إخفاق/خطأ**. استخدم الاختبار مستخدماً مؤقتاً مقصوراً على `kokilo_final_test_f9eec598` ثم أزيل بعده. محاولة أولية على SQLite أعطت خطأين بسبب collation `utf8mb4_bin` الخاص بـ MariaDB؛ تشغيل الاختبارات على المحرك المطلوب نجح، ولا يعد ذلك خللاً في مسار MariaDB.
- نسختا الاختبار المحليتان الموجودتان تحت `%TEMP%\kokilo-dual-1002f7e6f698441c9b6e30e3eb138fcc\one|two` لهما `APP_KEY` مختلف، قواعد ومستخدمون منفصلون، جلسات DB، cookies مختلفة ونطاق cookie غير مشترك، وCache/Queue/Filesystem بإعداداتهم الافتراضية المنفصلة ضمن مجلد كل تطبيق/قاعدته. عنواناهما المهيآن `http://127.0.0.1:18081` و`http://127.0.0.1:18082` لكنهما غير مستجيبين الآن؛ لا بريد مدير مهيأ في `.env` الاختباريتين. لم يُطبع أي سر أو كلمة مرور.
- `AppServiceProvider.php` لازم في إصدار Phase 1 لأنه يرفض هوية تثبيت غير معروفة عند الإقلاع؛ حذفه يعيد احتمال خدمة تثبيت بهوية غير صالحة. `MasterRouteIsolationTest.php` اختبار انحدار مناسب لحماية هذا الحاجز ومسارات Master، لكنه ليس اعتماداً تشغيلياً وقت النشر؛ يُضمّن ضمن التغييرات/الاختبارات ذات الصلة ولا يقتضي إدخال ميزات Grand Master كاملة إلى إصدار Phase 1.
- لا إصلاح كود إضافي مطلوب من هذا الفحص. لم تُشغّل المجموعة الكاملة ولم يحدث اتصال أو تعديل إنتاجي أو commit/push/deploy. ما يزال اختبار Linux/Hostinger PHP-FPM وCron وجذر الويب الفعلي، وتدقيق سجل migrations التاريخي لـ Branch 1، خارج هذا التحقق المحلي.
## مراجعة تكامل Git وسجل الهجرات — 2027-01-02

### حالة المراجع المحلية

- الفرع الحالي `feature/royal-burgundy-grand-master` عند `1e71e67d48d948d695e66af9abbe30d2e2a6f4f6`. يشير إليه أيضاً `origin/main` و`origin/HEAD` و`hotfix/production-security-20261231` في مراجع Git المحلية. لم يحدث `fetch`؛ لا تدل هذه المراجع على الحالة الحية للبعيد.
- `main` المحلي عند `6687123267ebe216ba3a1e029ca4eb952f0b6c84`، متأخر commit واحد عن HEAD.
- الفرع الذي تسميه `docs/production-update.md` هدفاً للنشر هو `feature/pixel-migrations-theme` عند `3b38283cc405e70657ded014dff9c00fe4ce8e5d`. قاعدة الدمج بينه وبين HEAD هي هذا commit؛ HEAD أمامه **6 commits، خلفه 0**. لا توجد اختلافات جانبية بين التاريخين المحليين.
- التثبيت Branch 1 وُصف سابقاً عند `297ea417202f024e46fd6e94d15b1f72fa253864`؛ وهو سلف HEAD بثلاثة commits، بينما فرع النشر الموثق أقدم منه بثلاثة commits. لا يمكن تأكيد ما هو مثبت فعلياً دون وصول إنتاجي، وهو ممنوع هنا.
- الـ six commits من الفرع الموثق تشمل تغييرات تصدير/واجهة، تثبيتات مستقلة، واجهات Grand Master، وتهيئة تخصيص خصومات الفواتير. لا تدمج الفرع كاملاً لإصدار Phase 1.
- `hotfix/production-security-20261231` ليس مرجعاً منفصلاً حالياً؛ يطابق HEAD، فيما تغييرات `composer.json` و`composer.lock` غير ملتزمة. الـ lock يغيّر Livewire `v4.4.12 → v4.4.14` وحزماً انتقالية و`mpdf 8.3.0 → 8.4.0`. افصلها كإصدار أمني مستقل بعد التحقق؛ لا تخلطها بملفات Phase 1 ولا تحذف اعتماديات يحتاجها البناء.

### قائمة ملفات Phase 1 المرشحة من شجرة العمل

هذه قائمة paths متغيرة حالياً مقارنة بـ HEAD، بعد استبعاد ملفات Composer ووثائق Grand Master/سير العمل غير التابعة لـ Phase 1. هي **مرشح مراجعة** وليست patch قابلاً للتطبيق على commit قديم دون dependency closure:
- `app/Console/Commands/AuditIntegrity.php`
- `app/Console/Commands/InspectSalesDiscountAllocations.php`
- `app/Console/Commands/ReconcileDeliveredOrders.php`
- `app/Enums/SypDenomination.php`
- `app/Livewire/Admin/Accounting/DailyExchangeRates.php`
- `app/Livewire/Admin/Delivery/BatchShow.php`
- `app/Livewire/Admin/Delivery/Companies.php`
- `app/Livewire/Admin/Expenses/Index.php`
- `app/Livewire/Admin/Orders/Create.php`
- `app/Livewire/Admin/Orders/Index.php`
- `app/Livewire/Admin/Orders/Show.php`
- `app/Livewire/Admin/Products/Index.php`
- `app/Livewire/Admin/PurchaseInvoices/Form.php`
- `app/Livewire/Admin/PurchaseInvoices/Show.php`
- `app/Livewire/Admin/SalesInvoices/Form.php`
- `app/Livewire/Admin/SalesInvoices/Show.php`
- `app/Livewire/Admin/Settings/Index.php`
- `app/Livewire/Admin/Setup/Wizard.php`
- `app/Livewire/Admin/Treasury/Index.php`
- `app/Livewire/Courier/Index.php`
- `app/Models/Bundle.php`
- `app/Models/Payment.php`
- `app/Models/PaymentAttempt.php`
- `app/Models/Product.php`
- `app/Models/ProductVariant.php`
- `app/Models/VerifiedExternalPaymentReference.php`
- `app/Providers/AppServiceProvider.php`
- `app/Services/AccountingControlAccountService.php`
- `app/Services/BundleCatalogService.php`
- `app/Services/CodCollectionService.php`
- `app/Services/DailyBusinessSummaryService.php`
- `app/Services/DailyExchangeRateService.php`
- `app/Services/DeliveredOrderReconciliationService.php`
- `app/Services/DeliveryCompanyReceivableService.php`
- `app/Services/DeliveryOperationsService.php`
- `app/Services/ExpenseDraftService.php`
- `app/Services/ExpensePostingService.php`
- `app/Services/InventoryService.php`
- `app/Services/InvoiceCreationService.php`
- `app/Services/OrderDeliveryCollectionService.php`
- `app/Services/OrderService.php`
- `app/Services/PaymentService.php`
- `app/Services/PromotionPricingService.php`
- `app/Services/ReportCenterService.php`
- `app/Services/SalesInvoiceService.php`
- `app/Services/StorefrontAdvanceApplicationService.php`
- `app/Services/StorefrontAdvanceRefundService.php`
- `app/Services/StorefrontCart.php`
- `app/Services/StorefrontOrderService.php`
- `app/Services/StorefrontPaymentService.php`
- `app/Services/StorefrontSettings.php`
- `app/Services/SupplierFulfillmentService.php`
- `app/Services/TreasuryService.php`
- `database/migrations/2027_01_01_121634_add_verified_external_payment_claims_and_advance_refund_links.php`
- `database/seeders/QuickDemoSeeder.php`
- `database/seeders/RolePermissionSeeder.php`
- `docs/audits/FINANCIAL_STABILIZATION_PHASE_1.md`
- `lang/ar/validation.php`
- `resources/views/livewire/admin/accounting/daily-exchange-rates.blade.php`
- `resources/views/livewire/admin/delivery/batch-show.blade.php`
- `resources/views/livewire/admin/delivery/companies.blade.php`
- `resources/views/livewire/admin/expenses/index.blade.php`
- `resources/views/livewire/admin/orders/index.blade.php`
- `resources/views/livewire/admin/orders/show.blade.php`
- `resources/views/livewire/admin/purchase-invoices/form.blade.php`
- `resources/views/livewire/admin/purchase-invoices/show.blade.php`
- `resources/views/livewire/admin/sales-invoices/form.blade.php`
- `resources/views/livewire/admin/sales-invoices/show.blade.php`
- `resources/views/livewire/admin/settings/index.blade.php`
- `resources/views/livewire/admin/setup/wizard.blade.php`
- `resources/views/livewire/admin/treasury/index.blade.php`
- `resources/views/livewire/storefront/cart.blade.php`
- `tests/Browser/financial-stabilization-phase1.spec.js`
- `tests/Feature/DailyExchangeRatesTest.php`
- `tests/Feature/DeliveredOrderReconciliationTest.php`
- `tests/Feature/DeliveryCompanyReceivableTest.php`
- `tests/Feature/DeliveryOperationsTest.php`
- `tests/Feature/DotAuditRegressionTest.php`
- `tests/Feature/FinancialReturnWorkflowTest.php`
- `tests/Feature/FinancialStabilizationInventoryTest.php`
- `tests/Feature/FinancialStabilizationPaymentTest.php`
- `tests/Feature/GuestCheckoutTest.php`
- `tests/Feature/IntegratedInvoicePaymentTest.php`
- `tests/Feature/IntegrityAuditCommandTest.php`
- `tests/Feature/InventoryRelationshipDisplayTest.php`
- `tests/Feature/ManualOrderMixedPromotionTest.php`
- `tests/Feature/MasterRouteIsolationTest.php`
- `tests/Feature/OrderAutomaticCollectionTest.php`
- `tests/Feature/OrderTransitionTest.php`
- `tests/Feature/Phase2BTreasurySettlementTest.php`
- `tests/Feature/QuickDemoSeederTest.php`
- `tests/Feature/ReportCenterTest.php`
- `tests/Feature/SalesInvoiceDiscountTest.php`
- `tests/Feature/ShamCashPaymentTest.php`
- `tests/Feature/StorefrontAdvanceApplicationTest.php`
- `tests/Feature/SupplierSourcedFulfillmentTest.php`
- `tests/Pest.php`
- `tests/Support/AutomaticCollectionFixture.php`
- `tests/Support/browser-financial-snapshot.php`
- `tests/Support/financial-concurrency-worker.php`
- `tests/Support/UsesIsolatedMariaDb.php`
- `tests/Unit/InspectSalesDiscountAllocationsTest.php`
- `tests/Unit/MariaDbFinancialConcurrencyTest.php`
- `tests/Unit/NonDestructiveFinancialRegressionTest.php`
- `tests/Unit/ProductProfitabilityIntegrityTest.php`
### اعتماديات موجودة في commits وليست تغييرات شجرة العمل

أي استخراج من قاعدة `297ea417202f024e46fd6e94d15b1f72fa253864` يحتاج على الأقل مراجعة/نقل تغييرات Phase 1 المعتمدة في HEAD: `app/Models/SettlementPayment.php`؛ `app/Services/AccountingReportService.php`, `PaymentService.php`, `ReportCenterService.php`, `ReturnService.php`, `SalesInvoiceDiscountService.php`؛ والهجرة `database/migrations/2026_12_30_060103_create_sales_invoice_discount_allocations_table.php`. كما يعتمد عزل التثبيت على `config/kokshoping.php`, `app/Support/IndependentInstallationGuard.php`, `app/Support/InstallationEntryPoint.php`, `bootstrap/app.php`, ونقطة الدخول والنشر المستقل.

يُضمّن `app/Providers/AppServiceProvider.php` و`tests/Feature/MasterRouteIsolationTest.php` في manifest. الاختبار الكامل يشغّل تسجيل routes وscheduler لهويات master وbranch؛ لذا dependency closure على قاعدة أقدم يشمل مراجعة `config/kokshoping.php`, `bootstrap/app.php`, `routes/web.php`, `routes/console.php`, `routes/master.php`, `EnsureMasterInstallation`, `EnsureGrandMaster`، ومسارات/مصادقة Master التي تُحمّل عند التسجيل. لا تُحذف assertions ولا يُدّعى اكتمال الاختبار إذا غابت اعتماديته. هذا لا يعني إدخال كامل تغييرات Grand Master تلقائياً؛ راجع أقل اعتماد مطلوب مع اختبار فعلي على worktree الإصدار.

### discrepancy سجل migrations

`docs/production-update.md` يذكر دمج أربعة migrations قديمة خاصة بالمصروفات/المرتجعات في migrations الإنشاء. Git يثبت حذف:

- `2026_12_05_072800_add_request_key_to_expenses`
- `2026_12_05_075124_add_financial_posting_links_to_expenses`
- `2026_12_05_082508_add_accrued_expense_links`
- `2026_12_05_120436_add_financial_return_note_and_disposition_fields`

وسجل المستودع يثبت دمج/حذف مجموعات تاريخية إضافية، منها `2026_12_02_000001_add_admin_user_fields`, `2026_12_05_131757_add_monetary_revaluation_tracking_to_financial_periods`, و`2026_12_12_075659_add_parcel_inspection_to_delivery_assignments`، ومجموعة أقدم في commit `c493225`. لذلك يلزم preflight لكل أسماء migration المحذوفة، schema الفعلي، وسجل `migrations`؛ لا نعرف من Git وحده أي مجموعة طُبقت على Branch 1.

الهجرتان اللتان يجب أن يحتويهما إصدار Phase 1 هما `2026_12_30_060103_create_sales_invoice_discount_allocations_table.php` (موجودة في HEAD، غائبة عن فرع النشر الموثق) ثم `2027_01_01_121634_add_verified_external_payment_claims_and_advance_refund_links.php` (غير ملتزمة). لا تعِد كتابة migrations تاريخية. الهجرة الثانية تنفذ إنشاء جدول ثم تعديل `payments` كعمليتي MariaDB DDL منفصلتين؛ DDL قد يعمل commit ضمنياً، وقد يطلب FK/unique index قفلاً أو بناءً لجدول `payments`. عند فشل جزئي: أبقِ الموقع في الصيانة، افحص `information_schema` وسجل migrations والنسخة الاحتياطية، ولا تعاود التشغيل أو تحذف الجدول/العمود تلقائياً. عمود الربط nullable وفريد، فلا يربط أو يحذف معاملات تاريخية تلقائياً. جدول المطالبات يبدأ فارغاً؛ لا يكتشف أو يرحّل التكرارات القديمة.

### preflight قراءة فقط بعد موافقة مستقلة

لا تُنفذ الأوامر التالية الآن. استخدم حساب القاعدة المقصودة فقط، و`-p` لإدخال كلمة المرور تفاعلياً؛ لا تستخدم `source .env` ولا تطبع الأسرار.

Branch 1:

```bash
cd /home/u767871946/kokilo-app
/usr/bin/php artisan migrate:status --no-interaction
mysql --host=localhost --user='<BRANCH1_DB_USER>' -p --database='u767871946_kokilo' --batch --raw -e "SELECT DATABASE() AS selected_database, VERSION() AS mariadb_version, CURRENT_USER() AS authenticated_account; SELECT migration FROM migrations WHERE migration IN ('2026_12_05_072800_add_request_key_to_expenses','2026_12_05_075124_add_financial_posting_links_to_expenses','2026_12_05_082508_add_accrued_expense_links','2026_12_05_120436_add_financial_return_note_and_disposition_fields','2026_12_02_000001_add_admin_user_fields','2026_12_05_131757_add_monetary_revaluation_tracking_to_financial_periods','2026_12_12_075659_add_parcel_inspection_to_delivery_assignments','2026_12_30_060103_create_sales_invoice_discount_allocations_table','2027_01_01_121634_add_verified_external_payment_claims_and_advance_refund_links') ORDER BY migration; SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('payments','settlement_payments','payment_attempts','sales_invoice_discount_allocations','verified_external_payment_references','migrations') ORDER BY table_name; SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='payments' AND column_name='refunded_settlement_payment_id';"
```

Branch 2 (pre-migration expectation is empty database):

```bash
cd /home/u767871946/kokilo-branch2
/usr/bin/php artisan migrate:status --no-interaction
mysql --host=localhost --user='u767871946_kokilo_v2' -p --database='u767871946_kokilo_branch2' --batch --raw -e "SELECT DATABASE() AS selected_database, VERSION() AS mariadb_version, CURRENT_USER() AS authenticated_account; SHOW TABLES;"
```

إذا لم تكن قاعدة Branch 2 فارغة، لا تنفذ خطوات fresh install؛ استخدم فحص Branch 1 للقراءة فقط مع هوية قاعدة Branch 2. قبل أي ترحيل لاحق، راجع مخرجات `kokilo:audit-integrity` و`accounting:inspect-discount-allocations`. أي تكرار ShamCash تاريخي يراجع باستخدام تطبيع المرجع ونطاق **وجهة الاستلام** المعتمد؛ لا تجمع حسب معرف الخزينة الداخلية ولا تعتبر الوجهة التاريخية معلومة إذا لم تحفظ في السجل. افحص كذلك refunds التاريخية غير المربوطة وأرصدة settlements، من دون UPDATE/DELETE أو ربط آلي.

### استراتيجية التكامل المقترحة — غير منفذة

- اسم الفرع المقترح بعد اعتماد قاعدة الإنتاج: `release/financial-stabilization-phase-1`.
- القاعدة المرشحة مؤقتاً: `297ea417202f024e46fd6e94d15b1f72fa253864` فقط إذا أكد المالك أنها SHA الفعلية المعتمدة لـ Branch 1. إذا كان `feature/pixel-migrations-theme` عند `3b38283...` هو الأساس المعتمد، يجب نقل commits الثلاثة الوسيطة أيضاً. لا يوجد حالياً إثبات خارجي لأي منهما.
- استخدم worktree جديداً بعد الموافقة؛ لا تدمج commits الستة كاملة، ولا تنفذ cherry-pick عمياء. استخرج manifest وظيفياً مع dependency closure، وراجع كل patch. اجعل تحديث Composer الأمني release مستقلّاً، ثم اختبر Phase 1 على lock المعتمد الناتج. احتفظ بشجرة العمل الحالية كاملة كما هي.
- لا يوجد أمر نشر آمن لـ Branch 1 حتى تنتهي مطابقة سجل migrations، التكرارات التاريخية، تقدير قفل payments، واختبار backup/restore. لBranch 2، نفّذ فقط runbook التثبيت المستقل بعد SHA معتمد وفحص قاعدة فارغة وهوية مستخدم صحيحة؛ لا تستخدم ترحيلات Branch 1 أو بياناته.

### حالة الإقفال

لا branch switch أو merge/rebase/cherry-pick/stash/commit/push/fetch، ولا اتصال إنتاج أو تشغيل migrations على قواعد أعمال. بقيت 110 مسارات العمل محفوظة. مرحلة التكامل والنشر متوقفة عند اعتماد SHA الفعلي، scope اعتماديات Master، وخطة سجل migrations لـ Branch 1.

### أوامر التكامل المقترحة — للمراجعة بعد اعتماد الأساس فقط

هذه أوامر مستقبلية مقترحة وليست منفذة. لا تستخدم SHA قبل أن يؤكد المالك أي مرجع يمثل قاعدة الإصدار المطلوبة. لا تنفذ `fetch` الآن؛ مقارنة refs هي حالة محلية مخزنة فقط.

```powershell
# بعد اعتماد SHA أساس صريح وإنشاء نسخة عمل جديدة دون تغيير الشجرة الحالية:
$releasePath = Join-Path (Split-Path (Get-Location) -Parent) 'KOKSHOPING-phase1-release'
git worktree add -b release/financial-stabilization-phase-1 $releasePath <APPROVED_BASE_SHA>
git -C $releasePath status --short
Set-Location $releasePath

# بعد نقل manifest المعتمد بمراجعة patch إلى worktree:
git diff --check
php artisan migrate:status --no-interaction
php artisan test --compact tests/Feature/IntegrityAuditCommandTest.php tests/Feature/FinancialStabilizationInventoryTest.php tests/Feature/FinancialStabilizationPaymentTest.php tests/Feature/MasterRouteIsolationTest.php
..\vendor\bin\pint --dirty --format agent
npm run build
```

لا يُنفذ `git merge` أو `cherry-pick` أو `rebase` أو `git apply` على كامل الفرع الحالي؛ commits الستة تخلط Phase 1 واعتماديات التثبيت المستقلة مع Grand Master. يجب إنشاء patch من manifest المعتمد بعد حل dependency closure ومراجعته على worktree الإصدار. أوامر نشر Branch 1 تظل محجوبة حتى preflight الهجرات والبيانات التاريخية والنسخة الاحتياطية واختبار الاستعادة. Branch 2 يحتاج مسار التثبيت الأولي المعتمد وفحص هوية القاعدة الفارغة، وليس ترقية Branch 1.
