<?php

namespace App\Providers;

use Illuminate\Foundation\DevCommands;
use Illuminate\Support\ServiceProvider;

class DevServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        DevCommands::artisan('serve --port=8021', 'server');
        DevCommands::artisan('schedule:work', 'schedule');
        DevCommands::artisan('queue:work --queue=polling,reviews,default --tries=1 --timeout=0', 'queue');
    }
}
