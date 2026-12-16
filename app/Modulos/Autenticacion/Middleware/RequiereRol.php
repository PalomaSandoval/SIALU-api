<?php

namespace App\Modulos\Autenticacion\Middleware;

use App\Modulos\Autenticacion\GestorSesion;
use App\Modulos\Autenticacion\Modelos\RolUsuario;
use Closure;
use Illuminate\Http\Request;

class RequiereRol
{
    public function __construct(private GestorSesion $session) {}

    public function handle(Request $request, Closure $next, string ...$roles)
    {
        $role = RolUsuario::normalize((string) $this->session->userValue('TipoUsuario', ''));
        abort_unless($this->session->authenticated() && in_array($role, array_map(RolUsuario::normalize(...), $roles), true), 403, 'No tiene autorización para acceder a este recurso.');

        return $next($request);
    }
}
