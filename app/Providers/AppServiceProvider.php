<?php

namespace App\Providers;

use App\Modulos\Autenticacion\AutorizacionService;
use App\Modulos\Autenticacion\DirectorioLdap;
use App\Modulos\Autenticacion\GestorSesion;
use App\Modulos\Autenticacion\LdapService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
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
        // Expensive read queries (events, threats, live Orion nodes): per signed-in user, so one account cannot keep
        // the API (served one request at a time) busy. The route group authenticates before this limiter runs.
        RateLimiter::for('sialu-consultas', function (Request $request) {
            $user = $this->app->make(GestorSesion::class)->userValue('IdUsuario');

            return Limit::perMinute(max(1, (int) config('security.consultas.per_minute', 30)))
                ->by('sialu-consultas:'.(is_int($user) ? $user : 'sin-sesion'))
                ->response(fn (Request $request, array $headers) => response()->json(
                    ['message' => 'Demasiadas consultas seguidas. Espere un momento e intente de nuevo.'], 429, $headers));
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
