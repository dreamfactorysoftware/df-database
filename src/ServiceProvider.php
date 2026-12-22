<?php
namespace DreamFactory\Core\Database;

class ServiceProvider extends \Illuminate\Support\ServiceProvider
{
    public function register()
    {
        // merge in df config, https://laravel.com/docs/packages#configuration
        $this->mergeConfigFrom(__DIR__ . '/../config/config.php', 'df');
    }

    public function boot()
    {
        // add migrations
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
    }
}
