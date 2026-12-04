<?php

namespace App\Providers;

use App\Models\Category;
use App\Models\User;
use App\Services\StorefrontSettings;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as ViewContract;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(StorefrontSettings::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::before(function (User $user): ?bool {
            return $user->hasRole('Super Admin') ? true : null;
        });

        View::composer('layouts.store', function (ViewContract $view): void {
            $settings = app(StorefrontSettings::class);
            $storefrontSettings = $settings->all();
            $brandDisplayName = app()->isLocale('ar')
                ? ($storefrontSettings['brand.name.ar'] ?? $storefrontSettings['brand.name.en'] ?? $storefrontSettings['store.name'] ?? 'KOKSHOPING')
                : ($storefrontSettings['brand.name.en'] ?? $storefrontSettings['store.name'] ?? 'KOKSHOPING');
            $activeCategoryIds = [];

            if (request()->routeIs('storefront.categories.show')) {
                $categoryParameter = request()->route('category');
                $currentCategory = $categoryParameter instanceof Category
                    ? $categoryParameter
                    : Category::query()->where('slug', $categoryParameter)->first(['id', 'parent_id']);

                while ($currentCategory && count($activeCategoryIds) < 12 && ! in_array($currentCategory->id, $activeCategoryIds, true)) {
                    $activeCategoryIds[] = $currentCategory->id;
                    $currentCategory = $currentCategory->parent_id
                        ? Category::query()->find($currentCategory->parent_id, ['id', 'parent_id'])
                        : null;
                }
            }

            $view->with([
                'storefrontSettings' => $storefrontSettings,
                'brandDisplayName' => $brandDisplayName,
                'brandColors' => $settings->brandColors(),
                'activeCategoryIds' => $activeCategoryIds,
                'navigationCategories' => Category::query()->publiclyVisible()
                    ->whereNull('parent_id')
                    ->orderBy('sort_order')
                    ->orderBy('name')
                    ->limit(8)
                    ->get(['id', 'name', 'slug']),
            ]);
        });
    }
}
