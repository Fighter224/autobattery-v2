<?php

namespace App\Providers;

use App\Console\Commands\BackUpSystems;
use App\Console\Commands\CheckLinks;
use App\Console\Commands\Demo;
use App\Console\Commands\Install;
use App\Console\Commands\Serve;
use App\Console\Commands\SyncSystems;
use App\Link\Refs;
use App\Link\StaffLogins;
use App\Models\Logins\HqUser;
use App\Support\SqlServer;
use App\Systems\Hq\Models\Location;
use App\Systems\Inventory\Models\Delivery;
use App\Systems\Inventory\Models\DeliveryLine;
use App\Systems\Inventory\Models\Product;
use App\Systems\Procurement\Models\PurchaseOrder;
use App\Systems\Procurement\Models\PurchaseOrderLine;
use App\Systems\Procurement\Models\Receipt;
use App\Systems\Procurement\Models\Supplier;
use App\Systems\Procurement\Models\SupplierProduct;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Table;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Model::shouldBeStrict(! $this->app->isProduction());
        Auth::provider('staff', fn ($app, array $config) => new StaffLogins($app['hash'], $config['model'], $config['system']));
        Connection::resolverFor('sqlsrv', fn (...$args) => new SqlServer(...$args));
        // A shared list changed on this computer: pages read it again.
        foreach ([Product::class, Location::class, HqUser::class, Supplier::class, SupplierProduct::class, Receipt::class, PurchaseOrder::class, PurchaseOrderLine::class, Delivery::class, DeliveryLine::class] as $shared) {
            Event::listen(["eloquent.saved: $shared", "eloquent.updated: $shared", "eloquent.deleted: $shared"], fn () => Refs::forget());
        }
        // Filters are always in view above the list and work as soon as one is chosen; the main choice of a page is its tabs (ListTabs).
        Table::configureUsing(fn (Table $table) => $table->filtersLayout(FiltersLayout::AboveContent)->deferFilters(false)->columnManager(false)
            ->filtersFormColumns(['default' => 1, 'sm' => 2, 'lg' => 4]));
        if ($this->app->runningInConsole()) {
            $this->commands([Install::class, Demo::class, SyncSystems::class, CheckLinks::class, BackUpSystems::class, Serve::class]);
        }
    }
}
