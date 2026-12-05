<?php

namespace App\Console\Commands;

use App\Models\Setting;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('production:refresh-brand-defaults {--confirm : تأكيد تحديث القيم الافتراضية القديمة فقط}')]
#[Description('استبدال قيم KOKSHOPING الافتراضية الظاهرة للعميل دون تغيير هوية مخصصة')]
class RefreshProductionBrandDefaults extends Command
{
    public function handle(): int
    {
        if (! app()->isProduction() || ! $this->option('confirm')) {
            $this->error('هذا الأمر مخصص للإنتاج ويتطلب الخيار --confirm.');

            return self::FAILURE;
        }

        $defaults = [
            'store.name' => ['KOKSHOPING', 'KOKILO'],
            'brand.name.ar' => ['KOKSHOPING', 'KOKILO'],
            'brand.name.en' => ['KOKSHOPING', 'KOKILO'],
            'storefront.seo_title' => ['KOKSHOPING | المتجر الإلكتروني', 'KOKILO | المتجر الإلكتروني'],
            'storefront.page.about' => [
                'KOKSHOPING منصة تجارة إلكترونية عربية متكاملة مرتبطة مباشرة بالمخزون والطلبات والإدارة.',
                'KOKILO منصة تجارة إلكترونية عربية متكاملة مرتبطة مباشرة بالمخزون والطلبات والإدارة.',
            ],
        ];

        $changed = DB::transaction(function () use ($defaults): int {
            $count = 0;

            foreach ($defaults as $key => [$oldValue, $newValue]) {
                $count += Setting::query()->where('key', $key)->where('value', $oldValue)->update(['value' => $newValue]);
            }

            return $count;
        });

        $this->info("حُدّثت {$changed} قيمة افتراضية؛ بقيت كل القيم المخصصة كما هي.");

        return self::SUCCESS;
    }
}
