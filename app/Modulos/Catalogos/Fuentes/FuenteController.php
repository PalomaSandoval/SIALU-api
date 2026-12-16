<?php

namespace App\Modulos\Catalogos\Fuentes;

use App\Http\Controllers\Controller;
use App\Modulos\Compartido\BaseDatos;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FuenteController extends Controller
{
    private const FIELDS = [
        'nombre' => 'Nombre', 'fabricante' => 'Fabricante', 'origen' => 'OrigenDatos',
        'metodo' => 'MetodoIntegracion', 'zona' => 'ZonaHoraria',
    ];
    public function __construct(private BaseDatos $database) {}

    private function call(int $action, array $parameters = []): array
    {
        return $this->database->callProcedureAll('dbo.sp_catcFuentes', ['Accion' => $action] + $parameters);
    }

    private function present(array $row): array
    {
        $id = (int) $row['IdFuente'];
        $iconPath = $this->iconPath($id);
        $result = ['id' => $id, 'vigente' => (bool) $row['Vigente'],
            'icono_url' => $iconPath === null ? null : "/api/v1/catalogos/fuentes/{$id}/icono?v=".Storage::disk('local')->lastModified($iconPath)];
        foreach (self::FIELDS as $field => $column) $result[$field] = (string) ($row[$column] ?? '');
        return $result;
    }

    private function iconPath(int $id): ?string
    {
        $disk = Storage::disk('local');
        foreach (['png', 'jpg', 'jpeg', 'webp'] as $extension) {
            $path = "source-icons/{$id}.{$extension}";
            if ($disk->exists($path)) return $path;
        }
        return null;
    }

    public function showIcon(int $id)
    {
        $this->find($id);
        $path = $this->iconPath($id);
        abort_if($path === null, 404, 'La fuente no tiene ícono.');
        $mime = match (pathinfo($path, PATHINFO_EXTENSION)) {
            'png' => 'image/png', 'webp' => 'image/webp', default => 'image/jpeg',
        };
        return response()->file(Storage::disk('local')->path($path), [
            'Content-Type' => $mime, 'Cache-Control' => 'private, no-store',
        ]);
    }

    public function uploadIcon(Request $request, int $id)
    {
        $this->find($id);
        $request->validate(['icono' => ['required', 'file', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048']]);
        $file = $request->file('icono');
        $extension = $file->extension();
        $disk = Storage::disk('local');
        $path = "source-icons/{$id}.{$extension}";
        abort_if($disk->putFileAs('source-icons', $file, "{$id}.{$extension}") === false, 500, 'No se pudo guardar el ícono.');
        foreach (['png', 'jpg', 'jpeg', 'webp'] as $oldExtension) {
            $oldPath = "source-icons/{$id}.{$oldExtension}";
            if ($oldPath !== $path) $disk->delete($oldPath);
        }
        return response()->json(['data' => $this->find($id)]);
    }

    public function index()
    {
        return response()->json(['data' => array_map($this->present(...), $this->call(4))]);
    }

    public function navigation()
    {
        $sources = [];
        foreach ($this->call(4) as $row) {
            $id = (int) $row['IdFuente'];
            $path = $this->iconPath($id);
            if ($path === null) continue;
            $sources[] = [
                'id' => $id,
                'nombre' => (string) $row['Nombre'],
                'icono_url' => "/api/v1/catalogos/fuentes/{$id}/icono?v=".Storage::disk('local')->lastModified($path),
            ];
        }
        return response()->json(['data' => $sources]);
    }

    public function show(int $id)
    {
        return response()->json(['data' => $this->find($id)]);
    }

    private function find(int $id): array
    {
        $row = $this->call(5, ['IdFuente' => $id])[0] ?? null;
        abort_if($row === null, 404, 'La fuente no existe.');
        return $this->present($row);
    }

    public function store(Request $request) { return $this->save($request); }
    public function update(Request $request, int $id) { return $this->save($request, $id); }

    private function save(Request $request, ?int $id = null)
    {
        if ($request->exists('vigente')) {
            throw ValidationException::withMessages(['vigente' => 'El estado de las fuentes no se puede modificar.']);
        }
        // On edit, metodo and zona may only repeat the stored value, and omitted optional fields keep it.
        $data = $request->validate([
            'nombre' => ['required', 'string', 'max:100'], 'fabricante' => ['nullable', 'string', 'max:100'],
            'origen' => ['nullable', 'string', 'max:200'], 'metodo' => [$id === null ? 'required' : 'sometimes', Rule::in(['API','SYSLOG','BD','ARCHIVO','AGENTE','WEF','OTRO'])],
            'zona' => [$id === null ? 'required' : 'sometimes', 'string', 'max:64', 'timezone:all'],
        ]);
        $result = DB::connection('sqlsrv')->transaction(function () use ($id, $data) {
            $current = $id === null ? null : $this->find($id);
            foreach (['metodo' => 'El método de integración', 'zona' => 'La zona horaria'] as $field => $label) {
                if ($current && array_key_exists($field, $data) && trim($data[$field]) !== $current[$field]) {
                    throw ValidationException::withMessages([$field => "{$label} no se puede modificar al editar una fuente."]);
                }
            }
            foreach ($this->call(4) as $row) {
                if ((int) $row['IdFuente'] !== $id && mb_strtolower(trim($row['Nombre'])) === mb_strtolower(trim($data['nombre']))) {
                    throw ValidationException::withMessages(['nombre' => 'Ya existe una fuente con ese nombre.']);
                }
            }
            $parameters = [];
            foreach (self::FIELDS as $field => $column) {
                $value = $current && ! array_key_exists($field, $data) ? ($current[$field] === '' ? null : $current[$field]) : ($data[$field] ?? null);
                $parameters[$column] = is_string($value) ? trim($value) : $value;
            }
            if ($id !== null) $parameters['IdFuente'] = $id;
            else $parameters['Vigente'] = 1;
            $saved = $this->call($id === null ? 1 : 3, $parameters)[0] ?? [];
            $savedId = $id ?? (int) ($saved['IdFuente'] ?? 0);
            abort_if($savedId < 1 || ($id !== null && (int) ($saved['FilasAfectadas'] ?? 0) !== 1), 409, 'No se pudo guardar la fuente.');
            return $this->find($savedId);
        });
        return response()->json(['data' => $result], $id === null ? 201 : 200);
    }
}
