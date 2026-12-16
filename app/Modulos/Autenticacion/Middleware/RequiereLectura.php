<?php

namespace App\Modulos\Autenticacion\Middleware;

use App\Modulos\Autenticacion\AutorizacionService;
use App\Modulos\Autenticacion\GestorSesion;
use App\Modulos\Autenticacion\Modelos\RolUsuario;
use App\Modulos\Compartido\Bitacora;
use Closure;
use Illuminate\Http\Request;

/**
 * Consulta de información operativa (monitoreo, reportes, eventos).
 *
 * - ADMINISTRADOR: permitido.
 * - LECTURA: solo GET/HEAD y solo con el permiso RolUsuario::READ_PERMISSION vigente.
 * - Cualquier otro rol: denegado.
 */
class RequiereLectura
{
    public function __construct(private GestorSesion $session, private AutorizacionService $authorization) {}

    public function handle(Request $request, Closure $next)
    {
        $role = RolUsuario::normalize((string) $this->session->userValue('TipoUsuario', ''));
        $allowed = $this->session->authenticated() && match ($role) {
            RolUsuario::ADMINISTRATOR => true,
            RolUsuario::READ_ONLY => $request->isMethodSafe() && $this->hasReadPermission(),
            default => false,
        };
        abort_unless($allowed, 403, 'No tiene autorización para acceder a este recurso.');

        return $next($request);
    }

    private function hasReadPermission(): bool
    {
        try {
            return $this->authorization->hasPermission(RolUsuario::READ_PERMISSION);
        } catch (\Throwable $exception) {
            app(Bitacora::class)->security('Error al evaluar el permiso de consulta. Acceso denegado.', ['exception' => get_class($exception)], 'error');

            return false;
        }
    }
}
