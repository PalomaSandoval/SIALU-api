<?php

namespace App\Modulos\Catalogos\Referencias;

use App\Http\Controllers\Controller;
use App\Modulos\Compartido\BaseDatos;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CatalogosReferenciaController extends Controller
{
    public function __construct(private BaseDatos $database) {}
    private function definition(string $reference): array
    {
        $definition = config('reference_catalogs.'.$reference);
        abort_unless(is_array($definition), 404);
        return $definition;
    }
    private function call(string $reference, int $action, array $parameters = []): array
    {
        return $this->database->callProcedureAll($this->definition($reference)['procedure'], ['Accion' => $action] + $parameters);
    }
    private function present(string $reference, array $row, ?array $roles = null): array
    {
        $definition = $this->definition($reference);
        $result = ['id' => (int) $row[$definition['id']], 'vigente' => in_array($row['Vigente'], [true, 1, '1'], true)];
        foreach ($definition['fields'] as $field => $spec) {
            $value = $row[$spec['column']] ?? null;
            $result[$field] = ($spec['numeric'] ?? false) ? ($value === null ? null : (int)$value) : (string)($value ?? '');
        }
        if ($reference === 'usuarios') {
            $roles ??= $this->roleNames([$row]);
            $result['rol'] = $roles[(int) ($row['IdTipoUsuario'] ?? 0)] ?? null;
        }
        return $result;
    }
    /**
     * Display names of the roles for the given user rows, resolved in a single query: catcTiposUsuarios.NombreVisible,
     * or Descripcion (the technical key) when it is missing.
     *
     * @return array<int, string>
     */
    private function roleNames(array $rows): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn ($row) => (int) ($row['IdTipoUsuario'] ?? 0), $rows))));
        if ($ids === []) return [];
        return DB::connection('sqlsrv')->table('dbo.catcTiposUsuarios')->whereIn('IdTipoUsuario', $ids)
            ->selectRaw("IdTipoUsuario, COALESCE(NULLIF(LTRIM(RTRIM(NombreVisible)), ''), Descripcion) AS Nombre")
            ->pluck('Nombre', 'IdTipoUsuario')
            ->mapWithKeys(fn ($name, $id) => [(int) $id => trim((string) $name)])
            ->filter(fn ($name) => $name !== '')
            ->all();
    }
    private function raw(string $reference, int $id): array
    {
        $row = $this->call($reference, 5, [$this->definition($reference)['id'] => $id])[0] ?? null;
        abort_if($row === null, 404, 'El registro no existe.');
        return $row;
    }
    public function index(string $reference)
    {
        $rows = $this->call($reference, 4);
        $roles = $reference === 'usuarios' ? $this->roleNames($rows) : null;
        return response()->json(['data' => array_map(fn ($row) => $this->present($reference, $row, $roles), $rows)]);
    }
    public function show(int $id, string $reference)
    {
        return response()->json(['data' => $this->present($reference, $this->raw($reference, $id))]);
    }
    public function store(Request $request, string $reference) { return $this->save($request, $reference); }
    public function update(Request $request, int $id, string $reference) { return $this->save($request, $reference, $id); }
    private function save(Request $request, string $reference, ?int $id = null)
    {
        if ($reference === 'severidad' && $id === null) abort(405, 'No se pueden agregar niveles de severidad.');
        if ($reference === 'severidad' && $request->exists('nivel')) {
            throw ValidationException::withMessages(['nivel' => 'El número de nivel es fijo.']);
        }
        $definition = $this->definition($reference);
        $rules = array_map(fn ($spec) => $spec['rules'], $definition['fields']);
        if ($reference === 'severidad') unset($rules['nivel']);
        if (($definition['manual_id'] ?? false) && $id === null) $rules['id'] = ['required','integer','min:0','max:255'];
        $data = $request->validate($rules);
        $result = DB::connection('sqlsrv')->transaction(function () use ($data, $reference, $id, $definition) {
            if ($reference === 'usuarios' && $id !== null) app(GuardiaAdministradores::class)->lock();
            $current = $id === null ? null : $this->raw($reference, $id);
            $parameters = [];
            foreach ($definition['fields'] as $field => $spec) {
                if ($reference === 'severidad' && $field === 'nivel') {
                    $parameters['Nivel'] = (int) $current['Nivel'];
                    continue;
                }
                // Update: an omitted field keeps its stored value; an explicit null or "" (null after
                // ConvertEmptyStringsToNull) clears an optional field.
                if ($current !== null && ! array_key_exists($field, $data)) {
                    $parameters[$spec['column']] = $current[$spec['column']] ?? null;
                    continue;
                }
                $value = $data[$field] ?? null;
                $parameters[$spec['column']] = ($spec['numeric'] ?? false) ? ($value === null || $value === '' ? null : (int) $value) : (is_string($value) ? trim($value) : $value);
                if (in_array('required', $spec['rules'], true) && is_string($value) && trim($value) === '') {
                    throw ValidationException::withMessages([$field => 'Este campo es obligatorio.']);
                }
            }
            foreach ($this->call($reference, 4) as $row) {
                if ($id !== null && (int) $row[$definition['id']] === $id) continue;
                foreach ($definition['unique'] as $field) {
                    if (mb_strtolower(trim((string) $row[$definition['fields'][$field]['column']])) === mb_strtolower(trim((string) ($data[$field] ?? '')))) {
                        throw ValidationException::withMessages([$field => 'Ya existe un registro con este valor.']);
                    }
                }
            }
            $savedId = $id;
            if ($id !== null) $parameters[$definition['id']] = $id;
            elseif ($definition['manual_id'] ?? false) {
                $savedId = (int) $data['id'];
                if ($this->call($reference, 5, [$definition['id'] => $savedId])) throw ValidationException::withMessages(['id' => 'El identificador ya está en uso.']);
                $parameters[$definition['id']] = $savedId;
            }
            if ($reference === 'usuarios') {
                $this->validateUserRelations($parameters, $current);
                // Changing the role of an active administrator must leave another administrator.
                if ($current && (int) $current['IdTipoUsuario'] !== (int) $parameters['IdTipoUsuario'] && app(GuardiaAdministradores::class)->isActiveAdministrator($current)) {
                    app(GuardiaAdministradores::class)->assertAnotherAdministrator((int) $current['IdUsuario']);
                }
                // Preserve access history; never clear it through the catalog form.
                foreach (['Intentos','Bloqueado','Fecha_Alta','UltimoAcceso','UltimaIP','UltimoHost'] as $column) {
                    $parameters[$column] = $current[$column] ?? match ($column) {
                        'Intentos', 'Bloqueado' => 0, 'Fecha_Alta' => now()->format('Y-m-d H:i:s'), default => null,
                    };
                }
                $parameters['Segundo_Apellido'] ??= '';
                $parameters['Uid'] = strtolower($parameters['Uid']);
            }
            if ($id === null) $parameters['Vigente'] = 1;
            $saved = $this->call($reference, $id === null ? 1 : 3, $parameters)[0] ?? [];
            if ($savedId === null) $savedId = (int) ($saved[$definition['id']] ?? 0);
            abort_if(($id !== null && (int) ($saved['FilasAfectadas'] ?? 0) !== 1) || ($savedId === null || $savedId < 1), 409, 'No se pudo guardar el registro.');
            return $this->present($reference, $this->raw($reference, $savedId));
        });
        return response()->json(['data' => $result], $id === null ? 201 : 200);
    }
    private function validateUserRelations(array $parameters, ?array $current): void
    {
        if ($current && (int)$current['IdUsuario'] === (int)app(\App\Modulos\Autenticacion\GestorSesion::class)->userValue('IdUsuario')) {
            abort_if((int)$current['IdTipoUsuario'] !== $parameters['IdTipoUsuario'] || strtolower($current['Uid']) !== strtolower($parameters['Uid']),409,'No puedes cambiar tu propia cuenta o rol desde este catálogo.');
        }
        foreach (['IdTipoUsuario' => ['dbo.catcTiposUsuarios','tipo_usuario']] as $column => [$table, $field]) {
            if ($parameters[$column] === null) continue;
            $relation = DB::connection('sqlsrv')->table($table)->where($column, $parameters[$column])->first(['Vigente']);
            if (! $relation || (! $relation->Vigente && (int) ($current[$column] ?? 0) !== $parameters[$column])) {
                throw ValidationException::withMessages([$field => 'Selecciona un registro vigente.']);
            }
        }
    }
    public function activate(int $id, string $reference) { return $this->state($reference, $id, true); }
    public function deactivate(int $id, string $reference) { return $this->state($reference, $id, false); }
    private function state(string $reference, int $id, bool $active)
    {
        if ($reference === 'severidad') abort(405, 'Los niveles de severidad no se pueden activar ni desactivar.');
        $result = DB::connection('sqlsrv')->transaction(function () use ($reference, $id, $active) {
            if ($reference === 'usuarios' && ! $active) app(GuardiaAdministradores::class)->lock();
            $current = $this->raw($reference, $id);
            if ($reference === 'usuarios' && ! $active && app(GuardiaAdministradores::class)->isActiveAdministrator($current)) {
                app(GuardiaAdministradores::class)->assertAnotherAdministrator($id);
            }
            if (!$active) app(\App\Modulos\Catalogos\Referencias\DependenciasCatalogo::class)->assertCanDeactivate($reference, $id);
            if (!$active) app(\App\Modulos\Catalogos\Ubicaciones\DependenciasUbicacion::class)->assertCanDeactivate($reference, $id);
            $this->call($reference, $active ? 6 : 2, [$this->definition($reference)['id'] => $id]);
            return $this->present($reference, $this->raw($reference, $id));
        });
        return response()->json(['data' => $result]);
    }
}
