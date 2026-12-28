<?php

namespace Tchoblond59\LaraLight;

use Illuminate\Support\ServiceProvider;
use Tchoblond59\LaraLight\Console\Commands\AutoSwitchOffCommand;

class LaraLightServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap the application services.
     *
     * @return void
     */
    public function boot()
    {
        $this->loadRoutesFrom(__DIR__.'/routes.php');
        $this->loadMigrationsFrom(__DIR__.'/migrations');
        if ($this->app->runningInConsole()) {
            $this->commands([
                AutoSwitchOffCommand::class,
            ]);
        }
    }

    /**
     * Register the application services.
     *
     * @return void
     */
    public function register(): void
    {
        $this->app->tag(LaraLightPlugin::class, \LaraHome\Contracts\Plugins\PluginInterface::class);
    }
}
