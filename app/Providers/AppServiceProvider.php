<?php

namespace App\Providers;

use App\Console\Commands\Demo;
use App\Console\Commands\Install;
use App\Console\Commands\SyncSystems;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Model::shouldBeStrict(! $this->app->isProduction());
        if ($this->app->runningInConsole()) {
            $this->commands([Install::class, Demo::class, SyncSystems::class]);
        }
    }
}
