<?php

namespace App\Providers;

use App\Modulos\Autenticacion\AutorizacionService;
use App\Modulos\Autenticacion\DirectorioLdap;
use App\Modulos\Autenticacion\GestorSesion;
use App\Modulos\Autenticacion\LdapService;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(DirectorioLdap::class, LdapService::class);
        $this->app->bind(\App\Modulos\Integraciones\Ingesta\AreaPreparacionRepository::class, \App\Modulos\Integraciones\Ingesta\AreaPreparacionArchivoRepository::class);
        $this->app->scoped(GestorSesion::class);
        $this->app->scoped(AutorizacionService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->app->make('session')->extend('file', function ($app) {
            return new \App\Modulos\Autenticacion\ManejadorSesionArchivo($app['files'], config('session.files'), 0);
        });
        foreach (['application', 'error', 'security', 'ldap', 'database', 'audit'] as $channel) {
            config()->set('logging.channels.sialu_'.$channel, [
                'driver' => 'daily',
                'path' => storage_path('logs/'.$channel.'.log'),
                'level' => config('logging.channels.daily.level', 'debug'),
                'days' => 30,
                'replace_placeholders' => true,
            ]);
        }
    }
}
