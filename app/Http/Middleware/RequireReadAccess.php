<?php

namespace App\Http\Middleware;

use App\Models\UserRole;
use App\Services\AuthorizationService;
use App\Services\SessionManager;
use App\Support\Logger;
use Closure;
use Illuminate\Http\Request;

/**
 * Consulta de información operativa (monitoreo, reportes, eventos).
 *
 * - ADMINISTRADOR: permitido.
 * - CONSULTA: solo GET/HEAD y solo con el permiso UserRole::READ_PERMISSION vigente.
 * - Cualquier otro rol: denegado.
 */
class RequireReadAccess
{
    public function __construct(private SessionManager $session, private AuthorizationService $authorization) {}

    public function handle(Request $request, Closure $next)
    {
        $role = UserRole::normalize((string) $this->session->userValue('TipoUsuario', ''));
        $allowed = $this->session->authenticated() && match ($role) {
            UserRole::ADMINISTRATOR => true,
            UserRole::READ_ONLY => $request->isMethodSafe() && $this->hasReadPermission(),
            default => false,
        };
        abort_unless($allowed, 403, 'No tiene autorización para acceder a este recurso.');

        return $next($request);
    }

    private function hasReadPermission(): bool
    {
        try {
            return $this->authorization->hasPermission(UserRole::READ_PERMISSION);
        } catch (\Throwable $exception) {
            app(Logger::class)->security('Error al evaluar el permiso de consulta. Acceso denegado.', ['exception' => get_class($exception)], 'error');

            return false;
        }
    }
}
