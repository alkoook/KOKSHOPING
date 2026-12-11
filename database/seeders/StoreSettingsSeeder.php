<?php

namespace Database\Seeders;

use App\Models\Setting;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class StoreSettingsSeeder extends Seeder
{
    public function run(): void
    {
        // Explicit opt-in; never reset unrelated settings or financial configuration.
        $refreshBranding = getenv('KOKILO_REFRESH_BRANDING') === '1';
        $publishPolicies = getenv('KOKILO_PUBLISH_POLICIES') === '1';
        $changed = 0;

        // The metadata mirrors StorefrontSettings::SETTING_GROUPS and PUBLIC_KEYS.
        $groups = [
            'company' => ['store.name' => 'كوكيلو'],
            'finance' => ['currency.default' => 'USD'],
            'localization' => ['locale.default' => 'ar'],
            'brand' => [
                'brand.name.ar' => 'كوكيلو',
                'brand.name.en' => 'KOKILO',
                'brand.slogan.ar' => 'شيءٌ من السحر',
                'brand.description' => 'كوكيلو، عالم من الاختيارات المميزة والتفاصيل الصغيرة التي تضيف لمسة من السحر إلى يومك. اكتشف منتجات تجمع بين الفائدة والجمال والقيمة.',
                'brand.color.primary' => '#3B1877',
                'brand.color.blue' => '#D8C39E',
                'brand.color.navy' => '#130926',
                'brand.color.light_indigo' => '#DED5F6',
                'brand.color.white' => '#F7F4EC',
            ],
            'store-information' => [
                'store.legal_name' => 'KOKILO',
                'store.phone' => '0956571037',
                'store.whatsapp' => '963956571037',
                'store.country' => 'سوريا',
            ],
            'storefront' => [
                'storefront.hero_headline' => 'اكتشف سحر التفاصيل',
                'storefront.hero_subtitle' => 'لأن التفاصيل الصغيرة تصنع الفرق، جمعنا لك في كوكيلو اختيارات مميزة تضيف إلى يومك شيئاً من السحر. اكتشف ما يناسبك واستمتع بتجربة تسوق مختلفة.',
                'storefront.announcement' => 'اختيارات مميزة، تفاصيل ساحرة، وتجربة تستحق الاكتشاف.',
                'storefront.footer_text' => 'كوكيلو — شيءٌ من السحر في كل اختيار.',
                'storefront.contact_phone' => '0956571037',
                'storefront.delivery_summary' => 'اختر طريقة التوصيل والمنطقة المناسبة لك، وتعرّف على التكلفة قبل تأكيد طلبك. استفد من عروض التوصيل المجاني على الطلبات المؤهلة.',
                'storefront.trust_summary' => 'أسعار واضحة، خيارات دفع مرنة، ومتابعة لطلبك حتى استلامه. فريق كوكيلو معك في كل خطوة.',
                'storefront.seo_title' => 'كوكيلو KOKILO | شيءٌ من السحر',
                'storefront.seo_description' => 'اكتشف عالم كوكيلو وتسوق مجموعة من المنتجات المميزة بأسعار واضحة، مع خيارات دفع وتوصيل مرنة وتجربة تسوق عربية سهلة في سوريا.',
                'storefront.sham_cash_instructions' => 'عند اختيار شام كاش، حوّل المبلغ الإجمالي إلى وجهة التحويل المحددة وأدخل رقم العملية بدقة. يبقى الطلب بانتظار التحقق من وصول الدفعة قبل استكمال إجراءات التجهيز والتوصيل.',
                'storefront.page.about' => <<<'TEXT'
أهلاً بك في عالم كوكيلو.

بدأت فكرة كوكيلو من إيماننا بأن الأشياء الصغيرة قادرة على صنع فرق كبير في تفاصيل حياتنا اليومية.

نسعى إلى تقديم مجموعة متنوعة من المنتجات التي تجمع بين الفائدة والجمال والابتكار، مع الاهتمام بالقيمة التي يحصل عليها كل عميل.

نعمل على بناء تجربة تسوق تقوم على الوضوح والاهتمام بالتفاصيل وسهولة الشراء والتواصل.

KOKILO — A Little Magic
شيءٌ من السحر.
TEXT,
                'storefront.page.delivery' => <<<'TEXT'
طرق التوصيل
يمكنك اختيار إحدى طرق التوصيل المتاحة عند إتمام الطلب، بحسب المنطقة التي تحددها.

تكلفة التوصيل
تختلف التكلفة بحسب الطريقة والمنطقة المختارة، وتُحتسب تلقائياً قبل تأكيد الطلب.

التوصيل المجاني
قد تتوفر عروض توصيل مجاني على منتجات محددة أو عند شراء عدد معين من القطع، وفق شروط العرض وطريقة التوصيل المختارة.

مدة التوصيل
تختلف المدة بحسب المنطقة وطريقة التوصيل وتوفر المنتجات والظروف التشغيلية.

يرجى التأكد من صحة رقم الهاتف وعنوان التوصيل. يمكنك متابعة حالة طلبك من خلال المتجر أو التواصل مع فريق خدمة العملاء.
TEXT,
                'storefront.page.contact' => <<<'TEXT'
فريق كوكيلو معك.

يسعدنا استقبال استفساراتك واقتراحاتك ومساعدتك في اختيار المنتجات ومتابعة طلباتك.

للتواصل، استخدم الهاتف أو واتساب الموضحين في المتجر. عند الاستفسار عن طلب سابق، يرجى تزويدنا برقم الطلب.

كوكيلو — شيءٌ من السحر.
TEXT,
            ],
            'numbering' => [
                'invoice.sales_prefix' => 'SI',
                'invoice.purchase_prefix' => 'PI',
            ],
            'invoice' => [
                'invoice.seller_name' => 'كوكيلو – KOKILO',
                'invoice.seller_phone' => '0956571037',
                'invoice.footer' => "شكراً لاختيارك كوكيلو.\nنتمنى أن نكون قد أضفنا إلى يومك شيئاً من السحر.\nKOKILO — A Little Magic",
                'invoice.terms' => 'يرجى الاحتفاظ بالفاتورة للرجوع إليها عند الحاجة. تخضع عمليات الاستبدال والإرجاع لسياسة المتجر وحقوق المستهلك المقررة.',
                'invoice.show_logo' => '1',
                'invoice.show_seller' => '1',
                'invoice.show_customer' => '1',
                'invoice.show_tax_registration' => '0',
                'invoice.show_signature_stamp' => '0',
                'invoice.thermal_width' => '80',
                'invoice.thermal_content_width' => '72',
                'invoice.thermal_margin' => '4',
                'invoice.thermal_font_size' => '10',
            ],
        ];

        // Only publish these drafts after the operator has reviewed and approved them.
        if ($publishPolicies) {
            $groups['storefront'] += [
                'storefront.page.returns' => <<<'TEXT'
المنتجات التالفة أو غير المطابقة
في حال استلام منتج تالف أو مختلف عن المطلوب، يرجى التواصل معنا وإرفاق رقم الطلب وصور توضح المشكلة. يتحمل المتجر تكاليف المعالجة والتوصيل الناتجة عن خطأ من جانبه.

الاستبدال والإرجاع
تُراجع الطلبات بحسب طبيعة المنتج وحالته وسبب الإرجاع، مع مراعاة حقوق المستهلك المقررة.

رسوم التوصيل
عند الإرجاع الاختياري، قد لا تكون رسوم التوصيل المنفذة قابلة للاسترداد، وفق شروط الطلب والحقوق المقررة للعميل.

استرداد الأموال
تتم مراجعة المبالغ المستحقة بعد قبول طلب الإرجاع والتحقق من حالة المنتج، ثم تنفيذ الاسترداد بالطريقة المتفق عليها مع العميل.
TEXT,
                'storefront.page.privacy' => <<<'TEXT'
البيانات التي نجمعها
قد تشمل البيانات الاسم ورقم الهاتف وعنوان التوصيل ومعلومات الطلب والدفع اللازمة لتنفيذ الشراء.

استخدام البيانات ومشاركتها
تُستخدم البيانات لمعالجة الطلبات وتنسيق التوصيل والتحقق من الدفعات وتقديم خدمة العملاء. قد تُشارك البيانات اللازمة لتنفيذ الطلب مع الجهات المعنية بالدفع والشحن والتوصيل.

ملفات تعريف الارتباط
قد يستخدم المتجر ملفات تعريف الارتباط والتخزين المحلي لحفظ التفضيلات والسلة وتحسين تجربة الاستخدام، بالإضافة إلى أدوات التحليل والتسويق عند تفعيلها.

حقوق العميل
يمكنك التواصل معنا للاستفسار عن بياناتك أو طلب تصحيحها أو حذفها، مع مراعاة متطلبات الاحتفاظ بالسجلات التجارية والمالية.
TEXT,
                'storefront.page.terms' => <<<'TEXT'
الطلبات
يرجى تقديم معلومات صحيحة وكاملة لضمان إمكانية التواصل والتوصيل.

الأسعار وتوفر المنتجات
تظهر أسعار المنتجات وتكاليف التوصيل والإجمالي المستحق قبل تأكيد الطلب. قد تتغير الأسعار والعروض للطلبات الجديدة. تخضع الطلبات للتحقق من توفر المنتجات وإمكانية تجهيزها وتوصيلها.

الدفع والتوصيل
يتم الدفع وفق الطريقة المختارة. تعتمد تكلفة التوصيل ومدته على المنطقة وطريقة الشحن والظروف التشغيلية.

الإلغاء والاسترجاع
تُعالج طلبات الإلغاء والاستبدال والإرجاع وفق سياسة المتجر وحقوق المستهلك المقررة.

خدمة العملاء
يمكنك التواصل معنا عبر قنوات التواصل المعتمدة للاستفسار عن الطلبات والمنتجات والخدمات.
TEXT,
            ];
        }

        // Replace recognized legacy defaults even without the explicit refresh flag.
        $legacy = [
            'store.name' => ['KOKSHOPING', 'KOKILO', 'Laravel'],
            'brand.name.ar' => ['KOKSHOPING', 'KOKILO'],
            'brand.name.en' => ['KOKSHOPING'],
            'brand.slogan.ar' => ['تسوقك الأذكى، كل يوم'],
            'brand.color.primary' => ['#4F46E5'],
            'brand.color.blue' => ['#2563EB'],
            'brand.color.navy' => ['#111827'],
            'brand.color.light_indigo' => ['#E0E7FF'],
            'brand.color.white' => ['#FFFFFF'],
            'storefront.hero_headline' => ['اختيارات يومية، بتجربة شراء أوضح'],
            'storefront.hero_subtitle' => ['تصفّح المنتجات المتاحة فعلياً، اختر التفاصيل المناسبة، وأكمل طلبك بخطوات قصيرة وآمنة.'],
            'storefront.footer_text' => ['متجر متكامل بتجربة عربية واضحة من التصفح حتى متابعة الطلب.'],
            'storefront.delivery_summary' => ['تظهر تفاصيل التوصيل بوضوح، ويمكنك متابعة حالة طلبك من المتجر.'],
            'storefront.trust_summary' => ['نراجع الدفع والمخزون قبل تأكيد الطلب، ونحفظ كل انتقال في سجل الطلب.'],
            'storefront.seo_title' => ['KOKILO | المتجر الإلكتروني', 'KOKSHOPING | المتجر الإلكتروني'],
            'storefront.seo_description' => ['تسوّق المنتجات المنشورة والمتاحة وتتبع طلبك بسهولة.'],
            'storefront.sham_cash_instructions' => ['حوّل المبلغ كاملاً ثم أدخل رقم عملية التحويل. سيبقى الطلب بانتظار المراجعة حتى يتأكد فريق المتجر من وصول الدفعة.'],
        ];

        $refreshable = [
            'store.name', 'storefront.hero_headline', 'storefront.hero_subtitle',
            'storefront.announcement', 'storefront.footer_text', 'storefront.delivery_summary',
            'storefront.trust_summary', 'storefront.seo_title', 'storefront.seo_description',
        ];

        // Copy only known PNGs into the public disk's required brand/ directory.
        // A missing source never clears an existing logo.
        $assets = [
            'brand.asset.primary_logo_path' => ['kokilo-logo-purple.png'],
            'brand.asset.dark_logo_path' => ['kokilo-logo-ivory.png'],
            'brand.asset.icon_path' => ['kok-icon-512.png'],
            'brand.asset.favicon_path' => ['kok-icon-64.png', 'kok-icon-32.png'],
            'brand.asset.og_image_path' => ['kokilo-og-image.png', 'kokilo-logo-purple.png'],
        ];

        DB::transaction(function () use ($groups, $legacy, $refreshable, $refreshBranding, $assets, &$changed): void {
            foreach ($groups as $group => $settings) {
                foreach ($settings as $key => $value) {
                    $existing = Setting::query()->where('key', $key)->lockForUpdate()->first();
                    $force = $refreshBranding && ($group === 'brand' || in_array($key, $refreshable, true));
                    $replaceLegacy = in_array($existing?->value, $legacy[$key] ?? [], true);

                    // Never change a configured currency, numbering, or locale.
                    if ($existing !== null && in_array($group, ['finance', 'numbering', 'localization'], true)) {
                        continue;
                    }
                    if ($existing !== null && trim((string) $existing->value) !== '' && ! $force && ! $replaceLegacy) {
                        continue;
                    }

                    $isPublic = ! in_array($group, ['numbering', 'invoice'], true);
                    $changed += $this->persist($key, $value, $group, $isPublic);
                }
            }

            foreach ($assets as $key => $filenames) {
                $existing = Setting::query()->where('key', $key)->lockForUpdate()->first();
                if (! $refreshBranding && $this->validStoredAsset($existing?->value)) {
                    continue;
                }

                $source = null;
                foreach ($filenames as $filename) {
                    foreach (['images/branding/KOKILO-Brand-Assets/', 'images/branding/'] as $directory) {
                        $candidate = public_path($directory.$filename);
                        if (is_file($candidate) && is_readable($candidate)) {
                            $source = $candidate;
                            break 2;
                        }
                    }
                }
                if ($source === null) {
                    $this->command?->warn('Missing branding file: '.implode(' or ', $filenames).'. Existing setting preserved.');

                    continue;
                }

                $bytes = file_get_contents($source);
                if ($bytes === false || ! str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
                    $this->command?->warn('Invalid PNG: '.basename($source).'. Existing setting preserved.');

                    continue;
                }

                $path = 'brand/kokilo-'.substr(hash('sha256', $bytes), 0, 20).'-'.basename($source);
                if (! Storage::disk('public')->exists($path) && ! Storage::disk('public')->put($path, $bytes)) {
                    throw new RuntimeException('Unable to store branding file: '.basename($source));
                }
                $changed += $this->persist($key, $path, 'brand-assets', false);
                if ($key === 'brand.asset.og_image_path' && basename($source) !== 'kokilo-og-image.png') {
                    $this->command?->warn('No dedicated social sharing image; using the approved logo.');
                }
            }
        });

        $this->command?->info("KOKILO settings: {$changed} records created or updated.");
        if (! $publishPolicies) {
            $this->command?->info('Return, privacy and terms drafts not published. Review before enabling KOKILO_PUBLISH_POLICIES.');
        }
        $this->command?->info('Financial mappings, payment destinations, Telegram, registration, and unknown business details were not changed.');
    }

    private function persist(string $key, string $value, string $group, bool $isPublic): int
    {
        $setting = Setting::query()->firstOrNew(['key' => $key]);
        $setting->fill([
            'value' => $value,
            'type' => 'string',
            'group' => $group,
            'is_public' => $isPublic,
        ]);

        if ($setting->exists && ! $setting->isDirty()) {
            return 0;
        }
        $setting->save();

        return 1;
    }

    private function validStoredAsset(mixed $path): bool
    {
        return is_string($path)
            && str_starts_with($path, 'brand/')
            && ! str_contains($path, '..')
            && ! str_contains($path, '\\')
            && Storage::disk('public')->exists($path);
    }
}
