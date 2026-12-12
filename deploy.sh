#!/usr/bin/env bash
set -Eeuo pipefail

APP_DIR="${HOME}/kokilo-app"
WEB_ROOT="${HOME}/domains/kokilo-sy.com/public_html"
BRANCH="feature/pixel-migrations-theme"

fail() { printf 'خطأ: %s\n' "$1" >&2; exit 1; }

[[ -d "$APP_DIR/.git" && -d "$WEB_ROOT" ]] || fail 'تحقق من مجلدي التطبيق و public_html قبل النشر.'
APP_DIR="$(cd "$APP_DIR" && pwd -P)"
WEB_ROOT="$(cd "$WEB_ROOT" && pwd -P)"
[[ "$APP_DIR" == "${HOME}/kokilo-app" && "$WEB_ROOT" == "${HOME}/domains/kokilo-sy.com/public_html" ]] || fail 'المسارات الفعلية لا تطابق بنية الاستضافة المحددة.'
[[ "$(dirname "$(dirname "$(dirname "$WEB_ROOT")")")" == "$HOME" ]] || fail 'عمق public_html لا يطابق مسار index.php.'

cd "$APP_DIR"
[[ "$(git branch --show-current)" == "$BRANCH" ]] || fail "يجب الانتقال أولًا إلى الفرع $BRANCH."
[[ -z "$(git status --porcelain --untracked-files=normal)" ]] || fail 'يوجد تعديل محلي على الخادم؛ راجعه قبل النشر.'
[[ -f .env ]] || fail 'ملف .env الإنتاجي مفقود.'
[[ -f public/build/manifest.json ]] || fail 'ارفع public/build المبني محليًا إلى التطبيق قبل النشر.'
[[ -f public/build/.kokilo-commit ]] || fail 'ملف ربط الأصول بالإصدار public/build/.kokilo-commit مفقود.'
[[ -x "$(command -v composer)" ]] || fail 'Composer غير متاح.'
[[ "${KOKILO_APPROVE_MIGRATIONS:-}" == 1 ]] || fail 'يلزم KOKILO_APPROVE_MIGRATIONS=1 بعد مراجعة الترحيـلات المعلقة.'
[[ -n "${KOKILO_BACKUP_FILE:-}" && -f "$KOKILO_BACKUP_FILE" && -s "$KOKILO_BACKUP_FILE" ]] || fail 'حدد KOKILO_BACKUP_FILE لنسخة قاعدة بيانات حديثة وغير فارغة قبل النشر.'
[[ "$KOKILO_BACKUP_FILE" == /* && "$KOKILO_BACKUP_FILE" != "$WEB_ROOT"/* ]] || fail 'يجب أن تكون النسخة الاحتياطية بمسار مطلق خارج public_html.'
[[ -n "$(find "$KOKILO_BACKUP_FILE" -maxdepth 0 -type f -mmin -1440 -print)" ]] || fail 'النسخة الاحتياطية أقدم من 24 ساعة؛ أنشئ نسخة جديدة وتحقق منها.'

[[ "${KOKILO_APPROVE_SCHEMA_CONSOLIDATION:-}" == 1 ]] || fail 'Schema consolidation requires explicit operator approval and a verified migration reconciliation plan before deployment.'

git fetch --prune origin "$BRANCH"
git merge-base --is-ancestor HEAD FETCH_HEAD || fail 'فرع الخادم يحتوي تعديلات/commits غير موجودة في origin؛ لن يُنشر إصدار مختلط.'
[[ "$(tr -d '\r\n' < public/build/.kokilo-commit)" == "$(git rev-parse FETCH_HEAD)" ]] || fail 'أصول Vite المرفوعة لا تطابق آخر commit للفرع.'
[[ -z "$(git rev-list HEAD..FETCH_HEAD)" ]] || printf 'توجد تحديثات للفرع؛ تحقق من النسخة الاحتياطية قبل الاستمرار.\n'

was_running=0
if [[ -f vendor/autoload.php && ! -f storage/framework/down && ! -f storage/framework/maintenance.php ]]; then
    php artisan down --retry=60
    was_running=1
fi

git merge --ff-only FETCH_HEAD

# Composer scripts may require proc_open on shared hosting; run discovery explicitly.
composer install --no-dev --prefer-dist --no-interaction --no-progress --no-scripts --no-plugins --optimize-autoloader
composer check-platform-reqs --no-dev
php artisan package:discover --ansi
php artisan config:clear
php artisan route:clear
php artisan view:clear
chmod -R u+rwX storage bootstrap/cache
php artisan migrate --force --no-interaction
php artisan production:check

[[ -L "$WEB_ROOT/storage" && "$(readlink "$WEB_ROOT/storage")" != "$APP_DIR/storage/app/public" ]] && fail 'رابط التخزين العام يشير إلى مسار مختلف.'
[[ ! -L "$WEB_ROOT/storage" && -e "$WEB_ROOT/storage" ]] && fail 'public_html/storage موجود وليس رابطًا؛ لن يُستبدل.'
[[ -d "$APP_DIR/storage/app/public" ]] || fail 'مجلد التخزين العام storage/app/public مفقود.'

mkdir -p "$WEB_ROOT/build"
tar -C public/build --exclude=manifest.json --exclude=.kokilo-commit -cf - . | tar -C "$WEB_ROOT/build" -xf -

if [[ -d public/images/branding/KOKILO-Brand-Assets ]]; then
    mkdir -p "$WEB_ROOT/images/branding/KOKILO-Brand-Assets"
    tar -C public/images/branding/KOKILO-Brand-Assets -cf - . | tar -C "$WEB_ROOT/images/branding/KOKILO-Brand-Assets" -xf -
fi

# Write the manifest last so references never precede copied versioned assets.
cp public/build/manifest.json "$WEB_ROOT/build/.manifest.json.kokilo-new"
mv -f "$WEB_ROOT/build/.manifest.json.kokilo-new" "$WEB_ROOT/build/manifest.json"

if [[ -f "$WEB_ROOT/index.php" && ! -f "$APP_DIR/storage/app/deployment-index.previous.php" ]]; then
    cp "$WEB_ROOT/index.php" "$APP_DIR/storage/app/deployment-index.previous.php"
fi

for asset in favicon.ico robots.txt .htaccess index.php; do
    [[ -f "public/$asset" ]] || continue
    cp "public/$asset" "$WEB_ROOT/.$asset.kokilo-new"
    mv -f "$WEB_ROOT/.$asset.kokilo-new" "$WEB_ROOT/$asset"
done

if [[ ! -L "$WEB_ROOT/storage" ]]; then
    ln -s "$APP_DIR/storage/app/public" "$WEB_ROOT/storage"
fi

php artisan config:cache
php artisan route:cache
php artisan view:cache

if [[ "$was_running" == 1 ]]; then
    php artisan up
fi

printf 'اكتمل النشر مع ترحيلات Laravel المعتمدة دون بذور تلقائية. تحقق من التطبيق والجدولة والطابور.\n'
