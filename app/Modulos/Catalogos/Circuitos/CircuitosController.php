<?php

namespace App\Modulos\Catalogos\Circuitos;

use App\Http\Controllers\Controller;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use PDOException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;
use App\Modulos\Compartido\BaseDatos;
use App\Modulos\Integraciones\Ingesta\IdentidadFuente;

/**
 * Administration of Orion circuits (/catalogos/circuitos-bestel): circuits, their Orion NodeID links and the
 * provider's escalation contacts. Reads use the 024 admin procedures (inactive rows included); circuit and contact writes use the
 * maintenance procedures of 022_procedimientos_circuitos_orion.sql, Accion=3 (update) or Accion=2 (logical deactivation); contacts may also be
 * added (Accion=1, 026_alta_contacto_proveedor.sql) or reactivated (Accion=4, 027_reactivar_contacto_proveedor.sql).
 * Circuits are added with their NodeID in one step (044 sp_AltaCircuitoOrion) and may be reactivated (046). Providers
 * are never deactivated: a request to drop service is per circuit, never for the provider. A circuit, active or not, may
 * also be deleted permanently with all its NodeID associations (045 sp_EliminarCircuitoOrion); its provider and the
 * provider's contacts are kept.
 * A contact's escalation order (OrdenEscalamiento) is not asked for nor returned: the 026 procedure keeps or derives it.
 * The circuit's NodeID is edited with the circuit (025 sp_AsignarNodoCircuitoOrion). It may be any Orion node with a
 * name, of any area and group; the circuit's switch is always that name.
 */
class CircuitosController extends Controller
{
    private const LOCK = 'SIALU:catalogos:circuitos-bestel';
    // THROW numbers of the 022, 025, 044 and 045 circuit procedures → [field, message]. Anything else is not a business rule.
    private const SQL_ERRORS = [
        52310 => [null, 'El circuito indicado no es válido.'],
        52311 => [null, 'Proveedor, switch, enlace, capacidad y CID son obligatorios.'],
        52312 => ['proveedor_id', 'El proveedor no existe o está inactivo.'],
        52313 => ['cid', 'Ya existe otro circuito con ese CID.'],
        52330 => [null, 'El medio de contacto indicado no es válido.'],
        52331 => [null, 'Proveedor, tipo y valor válidos son obligatorios.'],
        52332 => [null, 'El proveedor del contacto no existe o está inactivo.'],
        52340 => ['node_id', 'Selecciona un nodo de Orion válido.'],
        52341 => [null, 'El circuito no existe o está inactivo.'],
        52342 => ['node_id', 'El NodeID ya pertenece a otro circuito vigente.'],
        52343 => ['node_id', 'El circuito no tiene un nodo vigente de Orion.'],
        52350 => [null, 'El circuito indicado no es válido.'],
    ];

    public function __construct(private BaseDatos $database, private NodosCircuitosService $switchNames) {}

    public function index()
    {
        $source = $this->source();
        $nodes = [];
        foreach ($this->nodeRows($source) as $row) $nodes[$row['circuito_id']][] = $row;

        return response()->json(['data' => [
            'fuente_id' => $source,
            'proveedores' => $this->providerRows(),
            'circuitos' => array_map(fn (array $circuit) => $circuit + ['nodos' => $nodes[$circuit['id']] ?? []], $this->circuitRows()),
            'contactos' => array_map(fn (array $row) => array_diff_key($row, ['orden' => true]), $this->contactRows()),
        ]]);
    }

    /** GET /nodos: the Orion nodes a circuit may be linked to (any area and group, with a name), queried live. */
    public function nodes()
    {
        try {
            $nodes = $this->switchNames->nodes();
        } catch (Throwable) {
            abort(503, 'No fue posible obtener los nodos de Orion. Intenta de nuevo.');
        }
        return response()->json(['data' => $nodes]);
    }

    /**
     * POST /: a new circuit linked to one Orion node. The circuit and its NodeID association are inserted together by
     * 044 sp_AltaCircuitoOrion, inside the same locked transaction as the checks; the switch is the node's Orion name.
     */
    public function createCircuit(Request $request)
    {
        $data = $this->circuitInput($request);
        $source = $this->source();
        $switchName = $this->switchName($data['node_id']);

        $id = $this->write(function () use ($data, $switchName, $source) {
            $this->checkCircuit(null, $data, $switchName, $source);
            $result = $this->database->callProcedureOne('dbo.sp_AltaCircuitoOrion', [
                'IdProveedor' => $data['proveedor_id'], 'Switch' => $switchName, 'Enlace' => $data['enlace'],
                'CapacidadMbps' => $data['capacidad_mbps'], 'CID' => $data['cid'], 'IdFuente' => $source, 'NodeID' => $data['node_id'],
                'NombreResponsable' => $data['nombre_responsable'] ?? null, 'Direccion' => $data['direccion'] ?? null,
            ]);
            abort_if($result === null || (int) ($result['FilasAfectadas'] ?? 0) !== 1 || (int) ($result['IdCircuito'] ?? 0) < 1
                || (int) ($result['NodeID'] ?? 0) !== $data['node_id'], 500, 'El procedimiento no confirmó el alta del circuito.');
            return (int) $result['IdCircuito'];
        });

        return response()->json(['message' => "Circuito {$data['cid']} agregado: switch {$switchName} (NodeID {$data['node_id']}).",
            'data' => ['id' => $id]], 201);
    }

    public function updateCircuit(Request $request, int $id)
    {
        $data = $this->circuitInput($request);
        $source = $this->source();
        $switchName = $this->switchName($data['node_id']);

        $this->write(function () use ($id, $data, $switchName, $source) {
            $circuit = $this->activeCircuit($id);
            $this->checkCircuit($id, $data, $switchName, $source);
            $this->affectOne('dbo.sp_MantenerCircuito', [
                'Accion' => 3, 'IdCircuito' => $id, 'IdProveedor' => $data['proveedor_id'],
                'Switch' => $switchName, 'Enlace' => $data['enlace'],
                'CapacidadMbps' => $data['capacidad_mbps'], 'CID' => $data['cid'],
                'NombreResponsable' => array_key_exists('nombre_responsable', $data)
                    ? $data['nombre_responsable'] : $circuit['nombre_responsable'],
                'Direccion' => array_key_exists('direccion', $data)
                    ? $data['direccion'] : $circuit['direccion'],
            ], "El circuito {$circuit['cid']} cambió mientras lo editabas. Recarga la lista.");
            $link = $this->database->callProcedureOne('dbo.sp_AsignarNodoCircuitoOrion',
                ['IdCircuito' => $id, 'IdFuente' => $source, 'NodeID' => $data['node_id']]);
            abort_if($link === null || (int) ($link['NodeID'] ?? 0) !== $data['node_id'], 500, 'El procedimiento no confirmó el NodeID asignado.');
        });

        return response()->json(['message' => "Circuito {$data['cid']} actualizado: switch {$switchName} (NodeID {$data['node_id']})."]);
    }

    /** Fields of the circuit form (add and edit). */
    private function circuitInput(Request $request): array
    {
        $data = $this->trimInput($request)->validate([
            'proveedor_id' => ['required', 'integer', 'min:1'],
            'cid' => ['required', 'string', 'max:30', 'regex:/^[\x21-\x7E](?:[\x20-\x7E]*[\x21-\x7E])?$/'],
            'enlace' => ['required', 'string', 'max:150'],
            'nombre_responsable' => ['nullable', 'string', 'max:150'],
            'direccion' => ['nullable', 'string', 'max:200'],
            'capacidad_mbps' => ['required', 'integer', 'min:1', 'max:32767'],
            'node_id' => ['required', 'integer', 'min:1', 'max:2147483647'],
        ], [
            'cid.regex' => 'El CID solo admite letras, números y signos sin acentos.',
            'node_id.*' => 'Selecciona un nodo de Orion de la lista.',
        ]);
        return $this->trimmed($data);
    }

    /** The node's name in Orion, which becomes the circuit's switch: the node must exist and have a valid name. */
    private function switchName(int $nodeId): string
    {
        try {
            $node = $this->switchNames->node($nodeId);
        } catch (Throwable) {
            abort(503, 'No fue posible consultar el nodo en Orion. Intenta de nuevo.');
        }
        if ($node === null) {
            throw ValidationException::withMessages(['node_id' => "El NodeID {$nodeId} no existe en Orion."]);
        }
        if ($node['nombre'] === '') {
            throw ValidationException::withMessages(['node_id' => "El NodeID {$nodeId} no tiene nombre en Orion."]);
        }
        if (mb_strlen($node['nombre']) > 150) {
            throw ValidationException::withMessages(['node_id' => 'El nombre del switch en Orion supera 150 caracteres.']);
        }
        return $node['nombre'];
    }

    /**
     * Checks run inside the write lock, for a new circuit ($id null) or circuit $id: the NodeID is not linked to another
     * active circuit, the provider is active and the CID belongs to no other circuit (active or not).
     */
    private function checkCircuit(?int $id, array $data, string $switchName, int $source): void
    {
        $circuits = $this->circuitRows();
        foreach ($this->nodeRows($source) as $link) {
            if ($link['vigente'] && $link['node_id'] === $data['node_id'] && $link['circuito_id'] !== $id) {
                $owner = $this->find($circuits, $link['circuito_id']);
                if ($owner && $owner['vigente']) {
                    throw ValidationException::withMessages(['node_id' => "El NodeID {$data['node_id']} ({$switchName}) ya pertenece al circuito vigente "
                        ."CID {$owner['cid']} (Enlace {$owner['enlace']}). Cambia primero el nodo de ese circuito o desactívalo."]);
                }
            }
        }
        $provider = $this->find($this->providerRows(), $data['proveedor_id']);
        if (! $provider || ! $provider['vigente']) {
            throw ValidationException::withMessages(['proveedor_id' => 'Selecciona un proveedor vigente.']);
        }
        foreach ($circuits as $other) {
            if ($other['id'] !== $id && strcasecmp($other['cid'], $data['cid']) === 0) {
                throw ValidationException::withMessages(['cid' => "El CID {$data['cid']} ya pertenece a otro circuito".($other['vigente'] ? '.' : ' inactivo.')]);
            }
        }
    }

    public function deactivateCircuit(int $id)
    {
        $cid = $this->write(function () use ($id) {
            $circuit = $this->activeCircuit($id);
            $this->affectOne('dbo.sp_MantenerCircuito', ['Accion' => 2, 'IdCircuito' => $id],
                "El circuito {$circuit['cid']} ya estaba inactivo. Recarga la lista.");
            return $circuit['cid'];
        });

        return response()->json(['message' => "Circuito {$cid} desactivado: ya no aparece en la lista principal ni en Incidentes de Orion. "
            .'Sus datos se conservan en Inactivos.']);
    }

    public function reactivateCircuit(int $id)
    {
        $cid = $this->write(function () use ($id) {
            $circuit = $this->find($this->circuitRows(), $id);
            abort_if($circuit === null, 404, 'El circuito no existe.');
            abort_if($circuit['vigente'], 409, "El circuito {$circuit['cid']} ya está vigente. Recarga la lista.");
            $provider = $this->find($this->providerRows(), $circuit['proveedor_id']);
            if (! $provider || ! $provider['vigente']) {
                throw ValidationException::withMessages(['proveedor_id' => 'El proveedor del circuito está inactivo.']);
            }
            $source = $this->source();
            $nodeRows = $this->nodeRows($source);
            $links = array_values(array_filter($nodeRows, fn (array $link) => $link['circuito_id'] === $id && $link['vigente']));
            if (! $links) {
                throw ValidationException::withMessages(['node_id' => 'El circuito no tiene un nodo vigente de Orion.']);
            }
            $owners = $this->circuitRows();
            foreach ($links as $link) {
                foreach ($nodeRows as $other) {
                    if ($other['node_id'] !== $link['node_id'] || $other['circuito_id'] === $id || ! $other['vigente']) continue;
                    $owner = $this->find($owners, $other['circuito_id']);
                    if ($owner && $owner['vigente']) {
                        throw ValidationException::withMessages(['node_id' => "El NodeID {$link['node_id']} ya pertenece al circuito vigente CID {$owner['cid']}. Cambia primero el nodo de ese circuito."]);
                    }
                }
            }
            $this->affectOne('dbo.sp_ReactivarCircuitoOrion', ['IdCircuito' => $id, 'IdFuente' => $source],
                "El circuito {$circuit['cid']} cambió mientras lo reactivabas. Recarga la lista.");
            return $circuit['cid'];
        });

        return response()->json(['message' => "Circuito {$cid} reactivado. Volverá a mostrarse en Incidentes de Orion cuando su nodo tenga un incidente."]);
    }

    /**
     * DELETE /{id}: deletes circuit {id} (active or inactive) and every NodeID association it has, in one transaction
     * (045 sp_EliminarCircuitoOrion). Cannot be undone. The provider and its contacts are not touched.
     */
    public function deleteCircuit(int $id)
    {
        [$cid, $links] = $this->write(function () use ($id) {
            $circuit = $this->find($this->circuitRows(), $id);
            abort_if($circuit === null, 404, 'El circuito no existe o ya fue eliminado. Recarga la lista.');
            $result = $this->database->callProcedureOne('dbo.sp_EliminarCircuitoOrion', ['IdCircuito' => $id]);
            abort_if($result === null || ! array_key_exists('FilasAfectadas', $result), 500, 'El procedimiento no informó cuántas filas eliminó.');
            abort_if((int) $result['FilasAfectadas'] !== 1, 409, "El circuito {$circuit['cid']} ya había sido eliminado. Recarga la lista.");
            return [$circuit['cid'], (int) ($result['NodosEliminados'] ?? 0)];
        });

        $detail = $links === 1 ? 'su asociación de nodo' : ($links ? "sus {$links} asociaciones de nodo" : 'sin asociaciones de nodo');
        return response()->json(['message' => "Circuito {$cid} eliminado permanentemente con {$detail}. El proveedor y sus contactos se conservan."]);
    }

    /** POST /contactos: a new contact (provider + name) with one or more phones and e-mails. */
    public function createContact(Request $request)
    {
        $data = $this->contactInput($request, true);

        $this->write(function () use ($data) {
            $provider = $this->find($this->providerRows(), $data['proveedor_id']);
            if (! $provider || ! $provider['vigente']) {
                throw ValidationException::withMessages(['proveedor_id' => 'Selecciona un proveedor vigente.']);
            }
            foreach ($data['medios'] as $medium) $this->insertMedium($data['proveedor_id'], $data['nombre'], $medium, null);
        });

        return response()->json(['message' => "Contacto {$data['nombre']} agregado con ".self::mediaCount(count($data['medios'])).'.'], 201);
    }

    /**
     * PUT /contactos/{id}: saves the whole contact that medium {id} belongs to (its active media with the same provider
     * and name). Media sent with id are updated, media without id are added and active media left out are deactivated.
     */
    public function updateContact(Request $request, int $id)
    {
        $data = $this->contactInput($request, false);

        $this->write(function () use ($id, $data) {
            $contact = $this->activeContact($id);
            $current = array_column($contact['medios'], null, 'id');
            $kept = [];
            foreach ($data['medios'] as $index => $medium) {
                if ($medium['id'] === null) continue;
                abort_unless(isset($current[$medium['id']]), 409, 'El contacto cambió mientras lo editabas. Recarga la lista.');
                $this->checkPhone($medium, $index, $current[$medium['id']]);
                $kept[$medium['id']] = true;
                $row = $current[$medium['id']];
                if ($row['nombre'] === $data['nombre'] && $row['tipo'] === $medium['tipo'] && $row['valor'] === $medium['valor']) continue;
                $this->affectOne('dbo.sp_MantenerContactoProveedor', [
                    'Accion' => 3, 'IdContacto' => $medium['id'], 'IdProveedor' => $contact['proveedor_id'],
                    'NombreContacto' => $data['nombre'], 'Tipo' => $medium['tipo'], 'Valor' => $medium['valor'],
                ], 'El contacto cambió mientras lo editabas. Recarga la lista.');
            }
            // New media join the contact's escalation order: from the kept media (same name) or, if none is kept, the contact's own.
            $order = $kept ? null : $contact['orden'];
            foreach ($data['medios'] as $medium) {
                if ($medium['id'] === null) $this->insertMedium($contact['proveedor_id'], $data['nombre'], $medium, $order);
            }
            foreach ($current as $mediumId => $row) {
                if (! isset($kept[$mediumId])) {
                    $this->affectOne('dbo.sp_MantenerContactoProveedor', ['Accion' => 2, 'IdContacto' => $mediumId],
                        'El contacto cambió mientras lo editabas. Recarga la lista.');
                }
            }
        });

        return response()->json(['message' => "Contacto {$data['nombre']} actualizado."]);
    }

    /** POST /contactos/{id}/desactivar: deactivates every active phone and e-mail of the contact medium {id} belongs to. */
    public function deactivateContact(int $id)
    {
        $contact = $this->write(function () use ($id) {
            $contact = $this->activeContact($id);
            foreach ($contact['medios'] as $medium) {
                $this->affectOne('dbo.sp_MantenerContactoProveedor', ['Accion' => 2, 'IdContacto' => $medium['id']],
                    'El contacto cambió mientras lo desactivabas. Recarga la lista.');
            }
            return $contact;
        });

        $name = $contact['nombre'] !== '' ? $contact['nombre'] : 'sin nombre';
        return response()->json(['message' => "Contacto {$name} desactivado (".self::mediaCount(count($contact['medios'])).').']);
    }

    /** POST /contactos/{id}/reactivar: restores every inactive medium of the contact medium {id} belongs to. */
    public function reactivateContact(int $id)
    {
        $contact = $this->write(function () use ($id) {
            $rows = $this->contactRows();
            $medium = $this->find($rows, $id);
            abort_if($medium === null, 404, 'El contacto no existe.');
            abort_if($medium['vigente'], 409, 'El contacto ya está activo. Recarga la lista.');
            $provider = $this->find($this->providerRows(), $medium['proveedor_id']);
            abort_unless($provider && $provider['vigente'], 409, 'El proveedor está inactivo; no se puede reactivar el contacto.');
            $key = mb_strtolower($medium['nombre']);
            $group = array_values(array_filter($rows, fn (array $row) => $row['proveedor_id'] === $medium['proveedor_id']
                && mb_strtolower($row['nombre']) === $key));
            abort_if(count(array_filter($group, fn (array $row) => $row['vigente'])) > 0, 409,
                'El contacto ya tiene medios activos. Recarga la lista.');
            foreach ($group as $row) {
                $this->affectOne('dbo.sp_MantenerContactoProveedor', ['Accion' => 4, 'IdContacto' => $row['id']],
                    'El contacto cambió mientras lo reactivabas. Recarga la lista.');
            }
            return ['nombre' => $medium['nombre'], 'count' => count($group)];
        });

        $name = $contact['nombre'] !== '' ? $contact['nombre'] : 'sin nombre';
        return response()->json(['message' => "Contacto {$name} reactivado (".self::mediaCount($contact['count']).').']);
    }

    private function insertMedium(int $providerId, string $name, array $medium, ?int $order): void
    {
        $result = $this->database->callProcedureOne('dbo.sp_MantenerContactoProveedor', [
            'Accion' => 1, 'IdProveedor' => $providerId, 'NombreContacto' => $name,
            'Tipo' => $medium['tipo'], 'Valor' => $medium['valor'], 'OrdenEscalamiento' => $order,
        ]);
        abort_if($result === null || (int) ($result['FilasAfectadas'] ?? 0) !== 1 || (int) ($result['IdContacto'] ?? 0) < 1,
            500, 'El procedimiento no confirmó el alta del medio de contacto.');
    }

    private static function mediaCount(int $count): string
    {
        return $count === 1 ? '1 medio de contacto' : "{$count} medios de contacto";
    }

    /**
     * Validates a contact: name plus 1 to 20 media, each a type and a value. An e-mail must be valid; a phone is digits
     * only (7 to 15) except a stored phone kept unchanged (checked in updateContact, where the stored rows are known).
     */
    private function contactInput(Request $request, bool $creating): array
    {
        $input = $request->all();
        $input['nombre'] = is_string($input['nombre'] ?? null) ? trim($input['nombre']) : ($input['nombre'] ?? null);
        if (is_array($input['medios'] ?? null)) {
            $input['medios'] = array_map(fn ($m) => is_array($m) ? array_map(fn ($v) => is_string($v) ? trim($v) : $v, $m) : $m, $input['medios']);
        }
        $data = validator($input, ($creating ? ['proveedor_id' => ['required', 'integer', 'min:1']] : []) + [
            'nombre' => ['required', 'string', 'max:150'],
            'medios' => ['required', 'array', 'min:1', 'max:20'],
            'medios.*' => ['required', 'array'],
            'medios.*.id' => [$creating ? 'prohibited' : 'nullable', 'integer', 'min:1', 'distinct'],
            'medios.*.tipo' => ['required', Rule::in(['TELEFONO', 'CORREO'])],
            'medios.*.valor' => ['required', 'string', 'max:320'],
        ], [
            'nombre.required' => 'Escribe el nombre del contacto.',
            'medios.required' => 'Agrega al menos un teléfono o correo. Para quitar el contacto completo usa Desactivar.',
            'medios.min' => 'Agrega al menos un teléfono o correo. Para quitar el contacto completo usa Desactivar.',
            'medios.max' => 'Un contacto admite hasta 20 teléfonos y correos.',
            'medios.*.tipo.*' => 'Selecciona el tipo de cada medio: Teléfono o Correo electrónico.',
            'medios.*.valor.required' => 'Escribe el valor de cada teléfono o correo.',
        ])->validate();

        $seen = [];
        foreach ($data['medios'] as $index => &$medium) {
            $medium = ['id' => isset($medium['id']) ? (int) $medium['id'] : null, 'tipo' => $medium['tipo'], 'valor' => $medium['valor']];
            $position = $index + 1;
            if ($medium['tipo'] === 'CORREO' && filter_var($medium['valor'], FILTER_VALIDATE_EMAIL) === false) {
                throw ValidationException::withMessages(["medios.{$index}.valor" => "Medio {$position}: escribe un correo electrónico válido, por ejemplo nombre@dominio.com."]);
            }
            if ($medium['id'] === null) $this->checkPhone($medium, $index, null);
            $key = $medium['tipo'].'|'.($medium['tipo'] === 'CORREO' ? mb_strtolower($medium['valor']) : preg_replace('/\D/', '', $medium['valor']));
            if (isset($seen[$key])) {
                throw ValidationException::withMessages(["medios.{$index}.valor" => "Medio {$position}: {$medium['valor']} está repetido en este contacto."]);
            }
            $seen[$key] = true;
        }
        unset($medium);
        if ($creating) $data['proveedor_id'] = (int) $data['proveedor_id'];
        return $data;
    }

    /** A phone must be 7 to 15 digits, unless it is the stored phone of that medium, kept unchanged (e.g. "55 4000 2000"). */
    private function checkPhone(array $medium, int $index, ?array $stored): void
    {
        if ($medium['tipo'] !== 'TELEFONO' || preg_match('/^[0-9]{7,15}$/', $medium['valor'])) return;
        if ($stored && $stored['tipo'] === 'TELEFONO' && $stored['valor'] === $medium['valor']) return;
        $position = $index + 1;
        throw ValidationException::withMessages(["medios.{$index}.valor" => "Medio {$position}: el teléfono solo admite números, de 7 a 15 dígitos, sin espacios ni guiones."]);
    }

    private function source(): int
    {
        try {
            return IdentidadFuente::id('orion');
        } catch (RuntimeException $e) {
            Log::error('No fue posible resolver la fuente Orion para circuitos.', ['exception' => $e]);
            abort(503, 'No fue posible consultar los circuitos. Intenta de nuevo más tarde.');
        }
    }

    private function providerRows(): array
    {
        return array_map(fn (array $row) => [
            'id' => (int) $row['IdProveedor'], 'nombre' => trim((string) $row['Nombre']), 'vigente' => (bool) $row['Vigente'],
        ], $this->database->callProcedureAll('dbo.sp_ConsultarAdminProveedoresServicio'));
    }

    private function circuitRows(): array
    {
        return array_map(fn (array $row) => [
            'id' => (int) $row['IdCircuito'], 'proveedor_id' => (int) $row['IdProveedor'],
            'proveedor' => trim((string) $row['Proveedor']), 'proveedor_vigente' => (bool) $row['ProveedorVigente'],
            'cid' => trim((string) $row['CID']), 'switch' => trim((string) $row['Switch']), 'enlace' => trim((string) $row['Enlace']),
            'nombre_responsable' => $row['NombreResponsable'] === null ? null : trim((string) $row['NombreResponsable']),
            'direccion' => $row['Direccion'] === null ? null : trim((string) $row['Direccion']),
            'capacidad_mbps' => (int) $row['CapacidadMbps'], 'vigente' => (bool) $row['Vigente'],
        ], $this->database->callProcedureAll('dbo.sp_ConsultarAdminCircuitosOrion'));
    }

    private function nodeRows(int $source): array
    {
        return array_map(fn (array $row) => [
            'id' => (int) $row['IdCircuitoNodo'], 'circuito_id' => (int) $row['IdCircuito'],
            'node_id' => (int) $row['NodeID'], 'vigente' => (bool) $row['Vigente'],
        ], $this->database->callProcedureAll('dbo.sp_ConsultarAdminCircuitoNodosOrion', ['IdFuente' => $source]));
    }

    private function contactRows(): array
    {
        return array_map(fn (array $row) => [
            'id' => (int) $row['IdContacto'], 'proveedor_id' => (int) $row['IdProveedor'], 'proveedor' => trim((string) $row['Proveedor']),
            'nombre' => trim((string) ($row['NombreContacto'] ?? '')), 'tipo' => (string) $row['Tipo'], 'valor' => trim((string) $row['Valor']),
            'orden' => (int) $row['OrdenEscalamiento'], 'vigente' => (bool) $row['Vigente'], // orden: internal only, not sent to the client
        ], $this->database->callProcedureAll('dbo.sp_ConsultarAdminContactosProveedor'));
    }

    private function find(array $rows, int $id): ?array
    {
        foreach ($rows as $row) if ($row['id'] === $id) return $row;
        return null;
    }

    private function activeCircuit(int $id): array
    {
        $circuit = $this->find($this->circuitRows(), $id);
        abort_if($circuit === null, 404, 'El circuito no existe.');
        abort_unless($circuit['vigente'], 409, "El circuito {$circuit['cid']} está inactivo. Reactívalo antes de editarlo.");
        return $circuit;
    }

    /**
     * The active contact that medium {id} belongs to: every active medium with the same provider and name (case and
     * outer spaces ignored), as the page groups them. `orden` is the contact's escalation order (lowest of its media).
     */
    private function activeContact(int $id): array
    {
        $rows = $this->contactRows();
        $medium = $this->find($rows, $id);
        abort_if($medium === null, 404, 'El contacto no existe.');
        abort_unless($medium['vigente'], 409, 'El contacto está inactivo. Reactívalo antes de editarlo o recarga la lista.');
        $key = mb_strtolower($medium['nombre']);
        $media = array_values(array_filter($rows, fn (array $row) => $row['vigente'] && $row['proveedor_id'] === $medium['proveedor_id']
            && mb_strtolower($row['nombre']) === $key));
        return ['proveedor_id' => $medium['proveedor_id'], 'nombre' => $medium['nombre'],
            'orden' => min(array_column($media, 'orden')), 'medios' => $media];
    }

    /** Trims text fields before validation, so rules such as the CID pattern see the stored value. */
    private function trimInput(Request $request): Request
    {
        $request->merge(array_map(fn ($value) => is_string($value) ? trim($value) : $value, $request->all()));
        return $request;
    }

    private function trimmed(array $data): array
    {
        return array_map(fn ($value) => is_string($value) ? trim($value) : ($value === null ? null : (int) $value), $data);
    }

    /**
     * Runs the validation and the procedure call in one transaction under an exclusive application lock, so two
     * administrators cannot link the same NodeID to two circuits (the table has no unique filtered index).
     */
    private function write(Closure $callback): mixed
    {
        $db = DB::connection('sqlsrv');
        try {
            return $db->transaction(function () use ($db, $callback) {
                $lock = $db->selectOne("DECLARE @r int; EXEC @r=sys.sp_getapplock @Resource=?, @LockMode='Exclusive', @LockOwner='Transaction', @LockTimeout=5000; SELECT @r AS result", [self::LOCK]);
                abort_if((int) $lock->result < 0, 409, 'Otro administrador está modificando los circuitos. Intenta de nuevo en unos segundos.');
                return $callback();
            });
        } catch (QueryException|PDOException $e) {
            throw self::sqlError($e);
        }
    }

    private function affectOne(string $procedure, array $parameters, string $conflict): void
    {
        $result = $this->database->callProcedureOne($procedure, $parameters);
        abort_if($result === null || ! array_key_exists('FilasAfectadas', $result), 500, 'El procedimiento no informó cuántas filas cambió.');
        abort_if((int) $result['FilasAfectadas'] !== 1, 409, $conflict);
    }

    /** A business-rule THROW of the 022 maintenance procedures as a 422/503; any other database failure stays an error. */
    public static function sqlError(Throwable $e): Throwable
    {
        $code = 0;
        for ($current = $e; $current && ! $code; $current = $current->getPrevious()) {
            if ($current instanceof QueryException || $current instanceof PDOException) $code = (int) ($current->errorInfo[1] ?? 0);
        }
        if (! isset(self::SQL_ERRORS[$code])) return $e;
        [$field, $message] = self::SQL_ERRORS[$code];
        if ($code === 52323) return new HttpException(503, $message);
        return ValidationException::withMessages([$field ?? 'registro' => $message]);
    }
}
