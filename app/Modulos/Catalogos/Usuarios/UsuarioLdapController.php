<?php

namespace App\Modulos\Catalogos\Usuarios;

use App\Http\Controllers\Controller;
use App\Modulos\Autenticacion\DirectorioLdap;
use Illuminate\Http\Request;

class UsuarioLdapController extends Controller
{
    public function consultar(Request $request, DirectorioLdap $ldap)
    {
        $data = $request->validate(['uid' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9!_]+$/']]);
        $user = $ldap->findUser(strtolower(trim($data['uid'])));
        abort_if($user === null, 404, 'El usuario LDAP solicitado no existe.');

        return response()->json(['data' => $user]);
    }
}
