<?php

namespace App\Modulos\Autenticacion\Middleware;

use App\Modulos\Autenticacion\AutenticacionService;
use App\Modulos\Autenticacion\GestorSesion;
use App\Modulos\Compartido\Bitacora;
use Closure;
use Illuminate\Http\Request;
use Throwable;

class AutenticarSesion
{
    public function __construct(private AutenticacionService $auth, private GestorSesion $session, private Bitacora $logger) {}

    public function handle(Request $request, Closure $next)
    {
        try {
            $valid = $this->auth->validateSession();
        } catch (Throwable $exception) {
            $this->logger->security('Error al validar sesión.', ['exception' => get_class($exception)], 'error');
            $this->session->destroy();
            $valid = false;
        }
        abort_unless($valid, 401, 'Su sesión ha expirado o no es válida. Inicie sesión nuevamente.');

        return $next($request);
    }
}
