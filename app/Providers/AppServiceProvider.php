<?php

namespace App\Providers;

use App\Console\Commands\BackUpSystems;
use App\Console\Commands\CheckLinks;
use App\Console\Commands\Demo;
use App\Console\Commands\Install;
use App\Console\Commands\SyncSystems;
use App\Link\StaffLogins;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Model::shouldBeStrict(! $this->app->isProduction());
        Auth::provider('staff', fn ($app, array $config) => new StaffLogins($app['hash'], $config['model'], $config['system']));
        if ($this->app->runningInConsole()) {
            $this->commands([Install::class, Demo::class, SyncSystems::class, CheckLinks::class, BackUpSystems::class]);
        }
    }
}
