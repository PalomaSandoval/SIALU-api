<?php

namespace App\Modulos\Catalogos\Usuarios;

use App\Http\Controllers\Controller;
use App\Modulos\Autenticacion\Modelos\RolUsuario;

class PermisoController extends Controller
{
    public function __construct(private PermisoService $service) {}

    public function index()
    {
        return response()->json(['data' => array_map(fn ($item) => $item->toArray(), $this->service->all())]);
    }

    public function active()
    {
        return response()->json(['data' => array_map(fn ($item) => $item->toArray(), $this->service->active())]);
    }

    public function show(int $id)
    {
        return response()->json(['data' => $this->find($id)->toArray()]);
    }

    /** Permission keys the code checks by name: renaming them would silently remove that access for every role. */
    public const CODE_KEYS = [RolUsuario::READ_PERMISSION, 'USUARIO_LDAP_CONSULTAR'];

    public function update(PermisoRequest $request, int $id)
    {
        $item = $this->find($id);
        $normalize = fn (string $key) => mb_strtoupper(trim($key), 'UTF-8');
        abort_if(in_array($normalize($item->clave()), self::CODE_KEYS, true) && $normalize((string) $request->validated('clave')) !== $normalize($item->clave()),
            409, 'La clave de este permiso la usa SIALU y no se puede modificar.');

        return response()->json(['data' => $this->service->update($id, $request->validated('clave'), $request->validated('descripcion'))->toArray()]);
    }

    public function activate(int $id)
    {
        $this->find($id);

        return response()->json(['data' => $this->service->activate($id)->toArray()]);
    }

    public function deactivate(int $id)
    {
        $this->find($id);

        return response()->json(['data' => $this->service->deactivate($id)->toArray()]);
    }

    private function find(int $id)
    {
        $item = $this->service->find($id);
        abort_if($item === null, 404, 'El permiso solicitado no existe.');

        return $item;
    }
}
