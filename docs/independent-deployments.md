# تثبيتان مستقلان من مستودع KOKILO واحد

هذه وثيقة تجهيز لإصدار مستقبلي، وليست إذناً بالتنفيذ على الاستضافة. خلال هذه المرحلة لا يجوز الاتصال بخادم الإنتاج أو نسخ ملفات إليه أو تعديل أي قاعدة إنتاجية. يظل التثبيت الحالي على `https://kokilo-sy.com` وبقاعدة `u767871946_kokilo` كما هو. الفرع الثاني تثبيت مستقل داخل حساب Hostinger نفسه؛ العزل هنا منطقي على مستوى التطبيق وقاعدة البيانات، وليس عزلاً لنظام التشغيل أو حساب الاستضافة.

| الهدف | التطبيق | جذر الويب | قاعدة البيانات | النسخ الاحتياطية |
| --- | --- | --- | --- | --- |
| `branch1` | `/home/u767871946/kokilo-app` | `/home/u767871946/domains/kokilo-sy.com/public_html` | `u767871946_kokilo` | `/home/u767871946/kokilo-backups` |
| `branch2` | `/home/u767871946/kokilo-branch2` | `/home/u767871946/domains/branch2.kokilo-sy.com/public_html` | `u767871946_kokilo_branch2` | `/home/u767871946/kokilo-branch2-backups` |

لكل هدف `.env` ومفتاح `APP_KEY` ومستخدم قاعدة بيانات و`storage` وملفات `public/build` وجذر ويب وجلسات وذاكرة مؤقتة وطوابير وسجل أخطاء وجدولة ونسخ احتياطية مستقلة. لا توجد قاعدة تشغيل مشتركة أو `branch_id`. يمكن لاحقاً لخدمة تقارير مستقلة أن تقرأ صادرات أو واجهات قراءة فقط من الموقعين وتضيف هوية الفرع في مستودع التقارير؛ لا يعتمد أي موقع على خدمة التقارير.

## نقطة الدخول وحدود الضمان

ملف المستودع `public/index.php` يعمل مع بنية Laravel المحلية المعتادة، ويرفض التنفيذ بعد نسخه إلى `public_html`. يولّد `kokilo-deploy-target.sh render-entry` ملفاً مختلفاً لكل هدف بمسار تطبيق ثابت وهوية ثابتة. لا يختار المسار من HTTP Host أو معاملات الطلب. ملف الفرع الثاني يتطلب `.kokilo-installation` يحوي `branch2`. الفرع الأول يقبل غياب العلامة حفاظاً على توافق تثبيته القائم، ويرفض علامة خاطئة إن وجدت.

يفحص ملف الدخول مساره الفعلي ومسار `DOCUMENT_ROOT` الذي يمرره الخادم إذا كان متاحاً؛ كما يفحص المسار الفعلي للتطبيق وعلامة الهوية. **لا يستطيع PHP كشف كل ربط خاطئ لجذر الويب**: أثبت HTTP محلي على Windows أن خادم PHP المدمج قد يسوّي junction إلى جذر الفرع الأول قبل تشغيل PHP، وعندها تبدو معلومات المسار للبرنامج كأنها للفرع الأول. لذلك يرفض فحص ما قبل التفعيل الجذور ومجلدات التطبيق المرتبطة أو المتداخلة، ويلزم اختبار HTTP مستقل لكل نطاق بعد النشر وأثناء المراقبة. تغيير إعدادات خادم الويب أو الروابط بعد الفحص يستلزم إعادة الفحص. لم تُختبر طريقة تمرير `DOCUMENT_ROOT` في Hostinger أو روابط Linux في هذه المرحلة.

تتحقق أدوات `kokilo-deploy-target.sh` من الهدف المسموح، تطابق نسخة Git النظيفة مع commit مصرح به، PHP/Composer، المسارات، إعدادات البيئة والمخبأة، هوية قاعدة البيانات وصلاحية الوصول المعاكس، ملف Vite وبصمات النسخة الاحتياطية. أوامرها `preflight` و`render-entry` و`verify-active` فقط؛ لا تنفذ checkout أو migrations أو تبديل صيانة أو رفع ملفات. يبقى `deploy.sh` القديم موجوداً، لكنه ليس أداة نشر هذا التصميم. **لا تستخدمه لترقية الفرع الأول** قبل تسوية سجل الترحيلات التاريخية بمراجعة مستقلة.

## إعدادات كل تثبيت

في الفرع الثاني تُنشأ `.env` جديدة يدوياً؛ لا تُنسخ `.env` ولا `APP_KEY` أو بيانات الفرع الأول. القيم الآتية للفرع الثاني؛ يحافظ الفرع الأول على قيمه الفعلية ويُراجع قبل أي إصدار له:

```dotenv
APP_NAME=KOKILO
APP_ENV=production
APP_DEBUG=false
APP_URL=https://branch2.kokilo-sy.com
APP_KEY=<GENERATE_ON_BRANCH2_ONCE>
KOKILO_INSTALLATION=branch2
APP_LOCALE=ar
APP_FALLBACK_LOCALE=ar
DB_CONNECTION=mysql
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=u767871946_kokilo_branch2
DB_USERNAME=u767871946_kokilo_v2
DB_PASSWORD=<ENTER_PRIVATELY>
DB_URL=
DB_SOCKET=
SESSION_DRIVER=database
SESSION_COOKIE=kokilo_branch2_session
SESSION_DOMAIN=null
SESSION_SECURE_COOKIE=true
SESSION_CONNECTION=
CACHE_STORE=database
DB_CACHE_CONNECTION=
DB_CACHE_LOCK_CONNECTION=
QUEUE_CONNECTION=database
DB_QUEUE_CONNECTION=
DB_QUEUE_RETRY_AFTER=180
QUEUE_FAILED_DRIVER=database-uuids
FILESYSTEM_DISK=local
APP_MAINTENANCE_DRIVER=file
MAIL_MAILER=log
KOKSHOPING_SHAM_CASH_DESTINATION=
```

تبقى ملفات الجلسات والذاكرة المؤقتة والطوابير والمهام الفاشلة والقيود والسجلات داخل قاعدة ومجلدات التطبيق المختار. تبقى ملفات التقارير المؤقتة وملفات PDF داخل `storage/app/private` الخاص به. لا تضبط `SESSION_DOMAIN=.kokilo-sy.com`؛ الجلسة يجب أن تخص المضيف فقط. لا تضبط `DB_URL` أو اتصالات قاعدة مسماة توجه الجلسات أو القفل أو الطابور إلى قاعدة أخرى. اضبط تكاملات Telegram والدفع والتوصيل والبريد لكل تثبيت على حدة، وأبقها معطلة في الاختبار حتى تُراجع وجهاتها وأسرارها. لا تُضع الأسرار في الأوامر أو المستودع أو سجلات التحقق.

## تجهيز الفرع الثاني مستقبلاً، بعد موافقة المالك على الإصدار والتفعيل

أولاً يُراجع إصدار PHP **الخاص بالويب** للنطاق الثاني من لوحة Hostinger، بالإضافة إلى PHP CLI `/usr/bin/php` (المبلغ عنه 8.5.14) وComposer `/usr/local/bin/composer` (2.8.11). يلزم التأكد من أن جذري الويب منفصلان فعلياً، وأن مستخدم قاعدة الفرع الأول ممنوع أيضاً من قاعدة الفرع الثاني؛ المنع في الاتجاه العكسي وحده تحقق سابقاً. لا تفترض أن نجاح اختبار Windows يمثل سلوك PHP-FPM على Linux.

الأوامر الآتية مرجع للتنفيذ المستقبلي فقط، باستخدام commit وافق عليه المالك. لا تضع كلمة مرور قاعدة البيانات في سطر الأوامر. يظل `public_html` الثاني يحتوي `default.php` حتى وقت التفعيل:

```bash
set -euo pipefail
APP=/home/u767871946/kokilo-branch2
WEB=/home/u767871946/domains/branch2.kokilo-sy.com/public_html
RELEASE=REPLACE_WITH_APPROVED_40_CHARACTER_COMMIT
test "$(readlink -f "$WEB")" = "$WEB"
test "$(readlink -f /home/u767871946/domains/kokilo-sy.com/public_html)" = /home/u767871946/domains/kokilo-sy.com/public_html
git clone --no-checkout git@github-kokilo:alkoook/KOKSHOPING.git "$APP"
git -C "$APP" checkout --detach "$RELEASE"
cd "$APP"
/usr/local/bin/composer install --no-dev --prefer-dist --no-interaction --no-progress --no-scripts --no-plugins --optimize-autoloader
/usr/local/bin/composer check-platform-reqs --no-dev
umask 077
cp .env.example .env
# حرر .env بالقيم المستقلة أعلاه وبكلمة المرور التي يدخلها المالك مباشرة؛ اترك APP_KEY فارغاً حتى ينشئه الأمر التالي.
/usr/bin/env -i PATH=/usr/bin:/bin HOME=/home/u767871946 /usr/bin/php artisan key:generate --force --no-interaction
printf 'branch2\n' > .kokilo-installation
test ! -e bootstrap/cache/config.php
# يفشل قبل أي ترحيل إذا اختلفت البيئة أو هوية القاعدة أو كانت القاعدة غير فارغة.
/usr/bin/env -i PATH=/usr/bin:/bin HOME=/home/u767871946 /usr/bin/php -r '
require "vendor/autoload.php";
$targets = App\Support\IndependentInstallationGuard::productionTargets();
$env = Dotenv\Dotenv::parse(file_get_contents(".env"));
$errors = array_merge(App\Support\IndependentInstallationGuard::inspectEnvironment("branch2", $targets["branch2"], $env), App\Support\IndependentInstallationGuard::inspectDatabase($targets["branch2"], $env, $targets["branch1"]["database"]));
if ($errors) { fwrite(STDERR, implode("\n", $errors)."\n"); exit(1); }
$pdo = new PDO("mysql:host=localhost;port=".($env["DB_PORT"] ?? "3306").";dbname=".$env["DB_DATABASE"], $env["DB_USERNAME"], $env["DB_PASSWORD"], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if ($pdo->query("SHOW TABLES")->fetch() !== false) { fwrite(STDERR, "Branch 2 database is not empty.\n"); exit(1); }
echo "Branch 2 identity and empty database verified.\n";
'
/usr/bin/env -i PATH=/usr/bin:/bin HOME=/home/u767871946 /usr/bin/php artisan package:discover --no-interaction
/usr/bin/env -i PATH=/usr/bin:/bin HOME=/home/u767871946 /usr/bin/php artisan migrate --force --no-interaction
/usr/bin/env -i PATH=/usr/bin:/bin HOME=/home/u767871946 /usr/bin/php artisan migrate:status --no-interaction
/usr/bin/env -i PATH=/usr/bin:/bin HOME=/home/u767871946 /usr/bin/php artisan production:create-super-admin --confirm
```

أمر إنشاء المدير يطلب الاسم والبريد وكلمة مرور قوية وتأكيدها بشكل تفاعلي ومخفى؛ لا تمرر كلمة المرور في وسيطات الأمر. ينشئ أدوار وصلاحيات الإنتاج القياسية. لا تشغّل `DatabaseSeeder` أو `QuickDemoSeeder` أو أي بذور معاملات تجريبية. بعد المدير، يُجرى فحص محاسبي للقراءة فقط:

```bash
cd /home/u767871946/kokilo-branch2
/usr/bin/env -i PATH=/usr/bin:/bin HOME=/home/u767871946 /usr/bin/php artisan production:initialize-accounting --actor=REPLACE_WITH_ADMIN_EMAIL --dry-run --no-interaction
```

بعد موافقة المالك والمحاسب على العملة الوظيفية USD والفترة السنوية وخريطة الحسابات والخزائن، يمكن استعمال الأمر المؤكد أدناه؛ الأمر الفعلي يتطلب **كل** الخيارات ولا ينشئ أرصدة افتتاحية أو أسعار صرف مفترضة:

```bash
/usr/bin/env -i PATH=/usr/bin:/bin HOME=/home/u767871946 /usr/bin/php artisan production:initialize-accounting --actor=REPLACE_WITH_ADMIN_EMAIL --confirm --activate-usd --approve-usd --approve-period=REPLACE_WITH_CURRENT_YEAR --no-interaction
/usr/bin/env -i PATH=/usr/bin:/bin HOME=/home/u767871946 /usr/bin/php artisan production:check --strict-finance --no-interaction
```

إذا كان قرار العملة الوظيفية أو الخزائن مختلفاً، لا تنفذ الأمر المؤكد؛ استخدم معالج الإعداد بموافقاته المرحلية بعد مراجعة محاسبية. تُضبط أسعار الصرف والفترات والخزائن وطرق الدفع والتوصيل والضرائب والرصيد الافتتاحي المقصود يدوياً وبموافقة منفصلة. لا تبدأ مبيعات أو مشتريات قبل مطابقة حسابات الرقابة والقيد الافتتاحي إن وجد. لا تُنقل عملاء أو فواتير أو مخزون أو قيود أو مهام انتظار من الفرع الأول.

## الأصول ونقطة التفعيل

ابنِ Vite محلياً من **نفس** commit المعتمد باستخدام `npm ci` ثم `npm run build`. ضع SHA الكامل في `public/build/.kokilo-commit`؛ ارفع `public/build` وملفات العلامة المطلوبة إلى `APP/public` للفرع المختار فقط. لا تفترض وجود Node على Hostinger. ملفات البناء الحالية لم تُختبر على خادم الويب. إذا تقرر مشاركة أرشيف بناء واحد، افحص أنه لا يحوي URL أو مفتاحاً أو إعداداً خاصاً بتثبيت بعينه، وتحقق من SHA ومراجع manifest في كل هدف.

مثال أوامر البناء والرفع المستقبلي من بيئة محلية تحتوي Git وNode و`scp` و`tar`؛ يجب أولاً حفظ التغييرات في commit تمت مراجعته والموافقة عليه، ورفع ذلك commit إلى المستودع بموافقة منفصلة. لا تستخدم مجلد العمل الحالي غير الملتزم للبناء المعتمد:

```bash
RELEASE=REPLACE_WITH_APPROVED_40_CHARACTER_COMMIT
BUILD_DIR=REPLACE_WITH_NEW_EMPTY_LOCAL_PATH
git clone --no-checkout https://github.com/alkoook/KOKSHOPING.git "$BUILD_DIR"
git -C "$BUILD_DIR" checkout --detach "$RELEASE"
cd "$BUILD_DIR"
npm ci
npm run build
printf '%s\n' "$RELEASE" > public/build/.kokilo-commit
tar -czf kokilo-build.tgz -C public build
scp -P 65002 kokilo-build.tgz u767871946@92.113.18.180:/home/u767871946/kokilo-branch2/
```

بعد الرفع المعتمد، وعلى خادم الفرع الثاني فقط:

```bash
cd /home/u767871946/kokilo-branch2
tar -xzf kokilo-build.tgz -C public
rm kokilo-build.tgz
test "$(cat public/build/.kokilo-commit)" = "$RELEASE"
```

قبل لمس `WEB`، أنشئ نسخة خاصة بالفرع الثاني واستعدها إلى قاعدة اختبار منفصلة ثم أنشئ manifest النسخة الموصوف أدناه. شغّل من التطبيق المختار فقط:

```bash
cd /home/u767871946/kokilo-branch2
BACKUP=/home/u767871946/kokilo-branch2-backups/$(date -u +%Y%m%dT%H%M%SZ)
mkdir -p "$BACKUP"
chmod 700 "$BACKUP"
mysqldump --single-transaction --routines --triggers -h localhost -u u767871946_kokilo_v2 -p u767871946_kokilo_branch2 > "$BACKUP/database.sql"
tar -C "$APP" -cf "$BACKUP/storage.tar" storage
cp "$APP/.env" "$BACKUP/environment.env"
chmod 600 "$BACKUP"/*
```

استعد الملفات إلى مجلد اختبار وقاعدة اختبار مستقلة **قبل المتابعة**، وطابق النتائج. يلزم توفير قاعدة اختبار ومستخدم مستقلين لهذا الغرض؛ لا تستعد فوق أي قاعدة تشغيل. بعد نجاح الاستعادة الفعلية فقط، سجّل وقتها وأنشئ manifest:

```bash
export BACKUP RELEASE APP
/usr/bin/php -r '
$b = getenv("BACKUP"); $files = [];
foreach (["database" => "database.sql", "storage" => "storage.tar", "environment" => "environment.env"] as $kind => $name) { $files[$kind] = ["name" => $name, "sha256" => hash_file("sha256", "$b/$name")]; }
$manifest = ["database" => "u767871946_kokilo_branch2", "created_at" => gmdate(DATE_ATOM, filemtime("$b/database.sql")), "restore_verified_at" => gmdate(DATE_ATOM), "installed_commit" => getenv("RELEASE"), "build_manifest_sha256" => hash_file("sha256", getenv("APP")."/public/build/manifest.json"), "files" => $files];
file_put_contents("$b/manifest.json", json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
'
chmod 600 "$BACKUP/manifest.json"
bash kokilo-deploy-target.sh preflight branch2 "$RELEASE" "$BACKUP/manifest.json"
bash kokilo-deploy-target.sh render-entry branch2 "$RELEASE" "$BACKUP/manifest.json" > "$WEB/.index.php.kokilo-new"
```

بعد فحص محتوى الملف المولّد وقرار التفعيل، والأصول المرفوعة والتحقق من عدم وجود ملفات أو روابط غير متوقعة في جذر الفرع الثاني، تُنفّذ الأوامر التالية للفرع الثاني فقط:

```bash
test ! -e "$WEB/storage" && test ! -L "$WEB/storage"
test ! -e "$WEB/index.php" && test ! -L "$WEB/index.php"
test ! -e "$WEB/build" && test ! -L "$WEB/build"
for path in images .htaccess favicon.ico robots.txt; do
    test ! -e "$WEB/$path" && test ! -L "$WEB/$path"
done
test -f "$WEB/default.php" && test ! -L "$WEB/default.php"
ln -s "$APP/storage/app/public" "$WEB/storage"
cp -a "$APP/public/build" "$WEB/build"
cp -a "$APP/public/images" "$WEB/images"
cp "$APP/public/.htaccess" "$WEB/.htaccess"
cp "$APP/public/favicon.ico" "$APP/public/robots.txt" "$WEB/"
mv "$WEB/default.php" "$BACKUP/default.php"
mv "$WEB/.index.php.kokilo-new" "$WEB/index.php"
printf '%s\n' "$RELEASE" > "$APP/storage/app/.kokilo-installed-commit"
bash kokilo-deploy-target.sh verify-active branch2 "$RELEASE" "$BACKUP/manifest.json"
```

إذا فشل أمر فتوقف وراجع حالة الفرع الثاني قبل إعادة المحاولة. لا تنشر ملف `public/index.php` العام إلى أي `public_html`. افحص عبر HTTPS المستقل أن كل نطاق يصل إلى تطبيقه، وأن الصفحة لا تتبع رابط تخزين الفرع الآخر. نجاح `verify-active` على الملفات لا يثبت إعداد virtual host؛ يلزم فحص HTTP/Hostinger.

الفرع الأول يحتفظ بموقعه ونسخته الحالية. عند ترقية مستقبلية مستقلة له، يلزم قرار منفصل لتوافق الترحيلات التاريخية، ونسخة قابلة للاسترجاع، وcommit مصرح به، ثم `preflight branch1` وملف دخول مولّد للفرع الأول. لا يرقى تهيئة الفرع الثاني إلى دليل على سلامة ترقية الفرع الأول.

## جدولة مستقلة

بعد موافقة المالك وتفعيل الفرع الثاني، أضف له مهمة مستقلة كل دقيقة مع الإبقاء على مهمة الفرع الأول القائمة كما هي. يجب أيضاً مراجعة متغيرات البيئة التي يفرضها خادم الويب، لأن فحص CLI لا يثبت إعدادات PHP للويب:

```cron
* * * * * cd /home/u767871946/kokilo-branch2 && /usr/bin/env -i PATH=/usr/bin:/bin HOME=/home/u767871946 /usr/bin/php artisan schedule:run --no-interaction >> /home/u767871946/kokilo-branch2/storage/logs/scheduler.log 2>&1
```

`routes/console.php` يشغّل `background:run` كل دقيقة و`background:prune` يومياً؛ `background:run` يعالج طابوري `default,exports` ضمن نفس عملية الجدولة وبقفل قاعدة بيانات كل تثبيت. لا تضف عاملاً دائماً أو `queue:work` مكرراً. راقب `queue:failed` وسجلات المجدول لكل هدف على حدة. لا تنقل مهام فاشلة أو حجوزات أو مخرجات تقارير بين التثبيتين.

## نسخ احتياطي، استرجاع وتراجع

لكل هدف مجلد نسخ خاص خارج الويب بصلاحيات مقيدة. تحقق من `SELECT DATABASE(), CURRENT_USER()` ومنع مستخدم الهدف من قراءة قاعدة الهدف الآخر قبل أخذ نسخة. أنشئ dump متسقاً بـ `mysqldump --single-transaction --routines --triggers -h localhost -u <TARGET_DB_USER> -p <TARGET_DB> > database.sql`؛ يطلب `-p` كلمة المرور دون وضعها في سطر الأوامر. احفظ أرشيف `storage` كاملاً، ونسخة آمنة من `.env` و`APP_KEY`، وcommit المثبت وبصمة `manifest.json`. احتفظ بهذه المواد خارج `public_html` ولا ترفعها إلى Git. لا تعتبر الحجم أو التاريخ أو SHA وحدها دليلاً على قابلية الاسترجاع.

بعد استعادة SQL إلى **قاعدة اختبار جديدة** مستخدمها مقيد واستعادة `storage` والبيئة في مجلد اختبار مستقل، طابق الترحيلات وعدد القيود المالية وأرصدة الخزائن والذمم وسلامة التنزيلات؛ سجل وقت التجربة. manifest المطلوب للفحص يحوي `database` و`created_at` و`restore_verified_at` و`installed_commit` و`build_manifest_sha256`، إضافة إلى `files.database`, `files.storage`, `files.environment` مع `name` و`sha256` لكل ملف. يتحقق الفاحص من هوية القاعدة، حد 24 ساعة، مسار المجلد وبصمات الملفات؛ إثبات الاستعادة الفعلية يحتاج سجل التجربة البشرية أو الآلية. لا تستعد نسخة إنتاج قديمة فوق معاملات أحدث تلقائياً، ولا تعكس ترحيلات مالية آلياً.

التراجع عن التطبيق يعني إعادة commit والأصول وملف الدخول المتوافقين من أرشيف الإصدار السابق **بعد** التأكد من توافق المخطط، مع الحفاظ على `.env` و`storage` والبيانات الأحدث. إذا كانت الترحيلات غير متوافقة، أوقف التراجع واطلب خطة إصلاح forward-only منفصلة. استعادة قاعدة البيانات مسار طوارئ مختلف بموافقة محاسبية ومطابقة معاملات الفترة المفقودة، لا خطوة تلقائية في النشر. سجّل حالة الصيانة السابقة لكل تثبيت ولا ترفعها إلا إذا كان إجراء النشر نفسه قد وضعه في الصيانة.

## التحقق المحلي وحالة الجاهزية

توجد نسختان محليتان مستقلتان من المصدر الأصلي داخل مجلد `%TEMP%` المشار إليه في `%TEMP%/kokilo-dual-current.txt`، وقاعدتاهما `kokilo_isolation_one` و`kokilo_isolation_two` على MariaDB محلية مؤقتة بمنفذ `23316` ومستخدمين مقيدين ومفاتيح مختلفة. اختبارات `IndependentEntryPointTest` و`IndependentDeploymentGuardTest` تفحص الرفض والقبول؛ الاختبارات المالية والمشتريات والبيع المباشر والتوطين تُشغّل على قاعدة اختبار جديدة اسمها يحوي `test` بعد فحص الإعداد الفعلي. سجل النتائج الدقيقة في `independent-deployments-progress.md`.

الفرع الثاني **غير جاهز للإنتاج حالياً**: لم يُختبر PHP الويب أو virtual host وCron على Hostinger، ولم يُتحقق من صلاحية مستخدم الفرع الأول تجاه قاعدة الفرع الثاني، ولم تُعتمد خيارات التهيئة المالية والتكاملات، ولم يُنفذ نشر أو اختبار استرجاع على الاستضافة. تظل ترحيلات الفرع الأول التاريخية مانعاً مستقلاً لترقيته. المجموعة الكاملة تحت اللغة الإنجليزية تكشف ترجمات واجهة مفقودة خارج تصحيح أسماء الخزائن؛ واجهة الإنجليزية غير معتمدة للتفعيل.
