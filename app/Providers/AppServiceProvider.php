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
        //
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
            $view->with([
                'storefrontSettings' => app(StorefrontSettings::class)->all(),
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
