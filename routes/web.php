<?php

use App\Http\Controllers\ExpenseAttachmentController;
use App\Http\Controllers\SitemapController;
use App\Livewire\Admin\AuditLogs\Index as AuditLogsIndex;
use App\Livewire\Admin\Catalog\MasterData as CatalogMasterData;
use App\Livewire\Admin\Categories\Index as CategoriesIndex;
use App\Livewire\Admin\Customers\Index as CustomersIndex;
use App\Livewire\Admin\Customers\Show as CustomerShow;
use App\Livewire\Admin\Dashboard;
use App\Livewire\Admin\Expenses\Index as ExpensesIndex;
use App\Livewire\Admin\Inventory\Index as InventoryIndex;
use App\Livewire\Admin\Orders\Index as OrdersIndex;
use App\Livewire\Admin\Orders\Show;
use App\Livewire\Admin\Products\Form as ProductForm;
use App\Livewire\Admin\Products\Index as ProductsIndex;
use App\Livewire\Admin\PurchaseInvoices\Form as PurchaseInvoiceForm;
use App\Livewire\Admin\PurchaseInvoices\Index as PurchaseInvoicesIndex;
use App\Livewire\Admin\PurchaseInvoices\Show as PurchaseInvoiceShow;
use App\Livewire\Admin\Reports\Index as ReportsIndex;
use App\Livewire\Admin\SalesInvoices\Form as SalesInvoiceForm;
use App\Livewire\Admin\SalesInvoices\Index as SalesInvoicesIndex;
use App\Livewire\Admin\SalesInvoices\Show as SalesInvoiceShow;
use App\Livewire\Admin\Settings\Index as SettingsIndex;
use App\Livewire\Admin\Suppliers\Index as SuppliersIndex;
use App\Livewire\Admin\Suppliers\Show as SupplierShow;
use App\Livewire\Admin\Users\Index as UsersIndex;
use App\Livewire\Auth\Login;
use App\Livewire\Storefront\Cart as StorefrontCart;
use App\Livewire\Storefront\CategoryPage;
use App\Livewire\Storefront\Checkout;
use App\Livewire\Storefront\Home;
use App\Livewire\Storefront\Offers;
use App\Livewire\Storefront\OrderTracking;
use App\Livewire\Storefront\Page as StorefrontPage;
use App\Livewire\Storefront\ProductShow;
use App\Livewire\Storefront\Search as StorefrontSearch;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::livewire('/', Home::class)->name('storefront.home');
Route::livewire('/categories/{category:slug}', CategoryPage::class)->name('storefront.categories.show');
Route::livewire('/products/{product:slug}', ProductShow::class)->name('storefront.products.show');
Route::livewire('/search', StorefrontSearch::class)->name('storefront.search');
Route::livewire('/offers', Offers::class)->name('storefront.offers');
Route::livewire('/cart', StorefrontCart::class)->name('storefront.cart');
Route::livewire('/checkout', Checkout::class)->middleware('throttle:30,1')->name('storefront.checkout');
Route::livewire('/track', OrderTracking::class)->middleware('throttle:60,1')->name('storefront.tracking');
Route::livewire('/orders/{token}/success', OrderTracking::class)->name('storefront.orders.success');
Route::livewire('/orders/{token}/track', OrderTracking::class)->name('storefront.orders.track');
Route::livewire('/pages/{slug}', StorefrontPage::class)->name('storefront.pages.show');
Route::get('/sitemap.xml', SitemapController::class)->name('storefront.sitemap');
Route::view('/robots.txt', 'robots')->name('storefront.robots');

Route::livewire('/login', Login::class)->middleware('guest')->name('login');

Route::post('/logout', function (Request $request) {
    Auth::logout();
    $request->session()->invalidate();
    $request->session()->regenerateToken();

    return redirect()->route('login');
})->middleware('auth')->name('logout');

Route::prefix('admin')->middleware(['auth', 'user.active'])->name('admin.')->group(function (): void {
    Route::livewire('/dashboard', Dashboard::class)->middleware('permission:dashboard.view')->name('dashboard');
    Route::livewire('/categories', CategoriesIndex::class)->middleware('permission:categories.manage')->name('categories.index');
    Route::livewire('/catalog/master-data', CatalogMasterData::class)->middleware('permission:catalog.view')->name('catalog.master-data');
    Route::livewire('/products', ProductsIndex::class)->middleware('permission:catalog.view')->name('products.index');
    Route::livewire('/products/create', ProductForm::class)->middleware('permission:products.create')->name('products.create');
    Route::livewire('/products/{product}/edit', ProductForm::class)->middleware('permission:products.update')->name('products.edit');
    Route::livewire('/inventory', InventoryIndex::class)->middleware('permission:inventory.view')->name('inventory.index');
    Route::livewire('/customers', CustomersIndex::class)->middleware('permission:customers.manage')->name('customers.index');
    Route::livewire('/customers/{customer}', CustomerShow::class)->middleware('permission:customers.manage')->name('customers.show');
    Route::livewire('/suppliers', SuppliersIndex::class)->middleware('permission:suppliers.manage')->name('suppliers.index');
    Route::livewire('/suppliers/{supplier}', SupplierShow::class)->middleware('permission:suppliers.manage')->name('suppliers.show');
    Route::livewire('/orders', OrdersIndex::class)->middleware('permission:orders.view')->name('orders.index');
    Route::livewire('/orders/{order}', Show::class)->middleware('permission:orders.view')->name('orders.show');
    Route::livewire('/sales', SalesInvoicesIndex::class)->middleware('permission:sales.view')->name('sales.index');
    Route::livewire('/sales/create', SalesInvoiceForm::class)->middleware('permission:sales.create')->name('sales.create');
    Route::livewire('/sales/{invoice}', SalesInvoiceShow::class)->middleware('permission:sales.view')->name('sales.show');
    Route::livewire('/purchases', PurchaseInvoicesIndex::class)->middleware('permission:purchases.view')->name('purchases.index');
    Route::livewire('/purchases/create', PurchaseInvoiceForm::class)->middleware('permission:purchases.create')->name('purchases.create');
    Route::livewire('/purchases/{invoice}', PurchaseInvoiceShow::class)->middleware('permission:purchases.view')->name('purchases.show');
    Route::livewire('/expenses', ExpensesIndex::class)->middleware('permission:expenses.manage')->name('expenses.index');
    Route::get('/expenses/attachments/{attachment}', ExpenseAttachmentController::class)->middleware('permission:expenses.manage')->name('expenses.attachments.download');
    Route::livewire('/reports', ReportsIndex::class)->middleware('permission:reports.view')->name('reports.index');
    Route::livewire('/audit-logs', AuditLogsIndex::class)->middleware('permission:audit.view')->name('audit.index');
    Route::livewire('/users', UsersIndex::class)->middleware('permission:users.manage')->name('users.index');
    Route::livewire('/settings', SettingsIndex::class)->middleware('permission:settings.manage')->name('settings.index');
});
