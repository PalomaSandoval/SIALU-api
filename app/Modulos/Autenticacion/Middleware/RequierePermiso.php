<?php

namespace App\Modulos\Autenticacion\Middleware;

use App\Modulos\Autenticacion\AutorizacionService;
use App\Modulos\Compartido\Bitacora;
use Closure;
use Illuminate\Http\Request;

class RequierePermiso
{
    public function __construct(private AutorizacionService $authorization) {}

    public function handle(Request $request, Closure $next, string ...$permissions)
    {
        try {
            $allowed = $this->authorization->hasAllPermissions($permissions);
        } catch (\Throwable $exception) {
            app(Bitacora::class)->security('Error al evaluar un permiso. Acceso denegado.', ['exception' => get_class($exception)], 'error');
            $allowed = false;
        }
        abort_unless($allowed, 403, 'No tiene permiso para realizar esta operación.');

        return $next($request);
    }
}
