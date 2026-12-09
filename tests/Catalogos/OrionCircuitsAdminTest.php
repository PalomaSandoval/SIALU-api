<?php

/**
 * Administración de circuitos Orion (/api/v1/catalogos/circuitos-bestel). PHPUnit no está instalado: PHP plano,
 * sale con 1 si algo falla. Requiere la base SIALU con 022, 024, 026 y 027 instalados.
 *
 *   php tests/Catalogos/OrionCircuitsAdminTest.php
 *
 * Todas las escrituras corren dentro de una transacción que termina en ROLLBACK; al final se comprueba que
 * proveedores, circuitos, asociaciones y contactos quedaron idénticos a como estaban.
 */

use App\Http\Controllers\Catalogos\OrionCircuitsController;
use App\Services\Ingestion\SourceIdentity;
use App\Services\Catalogos\OrionSwitchNames;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$failures = 0;
function check(string $name, mixed $expected, mixed $actual): void
{
    global $failures;
    $ok = $expected === $actual;
    $failures += $ok ? 0 : 1;
    echo ($ok ? 'OK   ' : 'FAIL ').$name.($ok ? '' : ' — esperado '.var_export($expected, true).', obtenido '.var_export($actual, true))."\n";
}
/** Runs $call and returns 'ok', 'validation:<field>' or 'http:<status>'. */
function outcome(callable $call): string
{
    try {
        $call();
        return 'ok';
    } catch (ValidationException $e) {
        return 'validation:'.implode(',', array_keys($e->errors()));
    } catch (HttpException $e) {
        return 'http:'.$e->getStatusCode();
    }
}
function body(array $data): Request
{
    return Request::create('/', 'PUT', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($data));
}

$db = DB::connection('sqlsrv');
$source = SourceIdentity::id('orion');
// Orion falso: el filtro CERT/WAN real de OrionSwitchNames se aplica sobre estas filas (mayúsculas y espacios varían a propósito).
$orionRows = [
    ['NodeID' => 159, 'Caption' => 'chamizal.fcpys.uach.mx', 'Department' => 'CERT', 'City' => 'WAN'],
    ['NodeID' => 56, 'Caption' => 'Sw_FCA_Delicias_L3', 'Department' => 'CERT', 'City' => 'WAN'],
    ['NodeID' => 55, 'Caption' => 'Sw_FEI', 'Department' => 'CERT', 'City' => 'WAN'],
    ['NodeID' => 91, 'Caption' => 'Sw_Faciatec_Cuauhtémoc', 'Department' => 'CERT', 'City' => 'WAN'],
    ['NodeID' => 171, 'Caption' => ' Sw_Interno_Cuauhtémoc ', 'Department' => ' cert ', 'City' => 'wan '],
    ['NodeID' => 23, 'Caption' => 'Sw_Rectoria', 'Department' => 'CERT', 'City' => 'MAN'],
    ['NodeID' => 3, 'Caption' => 'dns.uach.mx', 'Department' => 'CERT-SERVERS', 'City' => 'WAN'],
    ['NodeID' => 900, 'Caption' => 'Sw_Otra_Area', 'Department' => 'OTRA', 'City' => 'WAN'],
    ['NodeID' => 901, 'Caption' => '', 'Department' => 'CERT', 'City' => 'WAN'],
];
$app->instance(OrionSwitchNames::class, new OrionSwitchNames(new class($orionRows) extends App\Integrations\Orion\OrionClient {
    public function __construct(private array $rows) {}
    public function query(string $swql): array
    {
        return preg_match('/NodeID = (\d+)/', $swql, $m) ? array_values(array_filter($this->rows, fn ($r) => $r['NodeID'] === (int) $m[1])) : $this->rows;
    }
}));
$controller = app(OrionCircuitsController::class);
$write = (new ReflectionMethod($controller, 'write'))->getClosure($controller);
$catalog = fn (): array => $controller->index()->getData(true)['data'];
$snapshot = fn (): string => json_encode($catalog(), JSON_UNESCAPED_UNICODE);
$byId = fn (array $rows): array => array_column($rows, null, 'id');
/** Rows Incidentes de Orion would show, from its own procedure (vigentes only). */
$incidentNodes = function (array $nodeIds) use ($db, $source): array {
    $rows = $db->select('EXEC dbo.sp_ConsultarCircuitosOrion @IdFuente=?, @NodeIDs=?', [$source, json_encode($nodeIds)]);
    $nodes = array_values(array_unique(array_map(fn ($row) => (int) $row->NodoOrigen, $rows)));
    sort($nodes);
    return $nodes;
};

// --- Rutas: sesión + rol ADMINISTRADOR en todas; ninguna desactiva proveedores.
$routes = array_filter(iterator_to_array(Route::getRoutes()), fn ($route) => str_contains($route->uri(), 'catalogos/circuitos-bestel'));
check('rutas de circuitos registradas', 8, count($routes));
check('todas exigen sesión y ADMINISTRADOR', true, array_reduce($routes, fn ($ok, $route) => $ok
    && in_array('sialu.auth', $route->gatherMiddleware(), true) && in_array('sialu.role:ADMINISTRADOR', $route->gatherMiddleware(), true), true));
check('no hay ruta de proveedor', false, (bool) array_filter($routes, fn ($route) => str_contains($route->uri(), 'proveedor')));

// --- Sin sesión, la API responde 401 y no entrega datos.
$http = require __DIR__.'/../../bootstrap/app.php';
$response = $http->make(Illuminate\Contracts\Http\Kernel::class)->handle(Request::create('/api/v1/catalogos/circuitos-bestel', 'GET', server: ['HTTP_ACCEPT' => 'application/json']));
check('GET sin sesión → 401', 401, $response->getStatusCode());
check('GET sin sesión no expone CID', false, str_contains((string) $response->getContent(), 'ETH'));

// --- Lectura: incluye datos actuales; los contactos se entregan como filas individuales.
$before = $snapshot();
$data = $catalog();
check('IdFuente es el configurado para Orion', $source, $data['fuente_id']);
$circuits = $byId($data['circuitos']);
$bestel = array_values(array_filter($data['proveedores'], fn ($p) => $p['nombre'] === 'Bestel'))[0] ?? null;
check('Bestel existe y está vigente', true, $bestel['vigente'] ?? null);
check('cuatro circuitos vigentes', 4, count(array_filter($data['circuitos'], fn ($c) => $c['vigente'])));
$byCid = array_column($data['circuitos'], null, 'cid');
$target = $byCid['26002-ETH-002'] ?? null;
$other = $byCid['26002-ETH-005'] ?? null;
check('circuito 26002-ETH-002 con NodeID 159', [159], array_column($target['nodos'] ?? [], 'node_id'));
check('nombres de contacto sin espacios sobrantes', true, in_array('Abraham Silva', array_column($data['contactos'], 'nombre'), true));
$allNodes = array_merge(...array_map(fn ($c) => array_column(array_filter($c['nodos'], fn ($n) => $n['vigente']), 'node_id'), $data['circuitos']));
sort($allNodes);
check('Incidentes muestra los cuatro NodeID antes de cambios', $allNodes, $incidentNodes($allNodes));

// --- Nodos elegibles: solo área CERT y grupo WAN, ordenados por nombre.
$eligible = $controller->nodes()->getData(true)['data'];
check('GET /nodos solo devuelve CERT/WAN con nombre', [159, 91, 56, 55, 171], array_column($eligible, 'node_id'));
check('nombre de Orion recortado', 'Sw_Interno_Cuauhtémoc', array_column($eligible, 'nombre', 'node_id')[171]);

// --- Validaciones del servidor (no escriben).
$node = $target['nodos'][0];
$edit = fn (array $circuit, array $changes = []) => body($changes + ['proveedor_id' => $circuit['proveedor_id'], 'cid' => $circuit['cid'],
    'enlace' => $circuit['enlace'], 'capacidad_mbps' => $circuit['capacidad_mbps'], 'node_id' => $circuit['nodos'][0]['node_id']]);
check('sin node_id rechazado', 'validation:node_id', outcome(fn () => $controller->updateCircuit(body(['proveedor_id' => $other['proveedor_id'], 'cid' => $other['cid'],
    'enlace' => $other['enlace'], 'capacidad_mbps' => $other['capacidad_mbps']]), $other['id'])));
check('NodeID de grupo MAN rechazado', 'validation:node_id', outcome(fn () => $controller->updateCircuit($edit($other, ['node_id' => 23]), $other['id'])));
check('NodeID de CERT-SERVERS rechazado', 'validation:node_id', outcome(fn () => $controller->updateCircuit($edit($other, ['node_id' => 3]), $other['id'])));
check('NodeID de otra área rechazado', 'validation:node_id', outcome(fn () => $controller->updateCircuit($edit($other, ['node_id' => 900]), $other['id'])));
check('NodeID inexistente rechazado', 'validation:node_id', outcome(fn () => $controller->updateCircuit($edit($other, ['node_id' => 999999]), $other['id'])));
check('NodeID sin nombre en Orion rechazado', 'validation:node_id', outcome(fn () => $controller->updateCircuit($edit($other, ['node_id' => 901]), $other['id'])));
$message = '';
try { $controller->updateCircuit($edit($other, ['node_id' => 159]), $other['id']); } catch (ValidationException $e) { $message = $e->errors()['node_id'][0] ?? ''; }
check('NodeID de otro circuito vigente → error claro', true, str_contains($message, 'NodeID 159') && str_contains($message, 'CID 26002-ETH-002'));
check('THROW 52342 → error de validación en node_id', 'validation:node_id', outcome(fn () => $write(fn () => app(App\Support\Database::class)->callProcedureOne('dbo.sp_AsignarNodoCircuitoOrion', [
    'IdCircuito' => $other['id'], 'IdFuente' => $source, 'NodeID' => 159]))));
check('datos intactos tras los rechazos', $before, $snapshot());
check('CID duplicado rechazado', 'validation:cid', outcome(fn () => $controller->updateCircuit($edit($other, ['cid' => '26002-eth-002']), $other['id'])));
check('capacidad 0 rechazada', 'validation:capacidad_mbps', outcome(fn () => $controller->updateCircuit($edit($other, ['enlace' => 'B', 'capacidad_mbps' => 0]), $other['id'])));
// Contactos: un contacto es proveedor + nombre con todos sus teléfonos y correos; se guarda y desactiva completo.
$mediaOf = fn (array $rows, string $name): array => array_values(array_filter($rows, fn ($c) => $c['vigente'] && mb_strtolower($c['nombre']) === mb_strtolower($name)));
$abraham = $mediaOf($data['contactos'], 'Abraham Silva');
$aPhone = array_values(array_filter($abraham, fn ($c) => $c['tipo'] === 'TELEFONO'))[0];
$aMail = array_values(array_filter($abraham, fn ($c) => $c['tipo'] === 'CORREO'))[0];
check('Abraham Silva tiene teléfono con formato anterior y correo', [false, true], [ctype_digit($aPhone['valor']), (bool) $aMail]);
check('la API ya no expone el orden de escalamiento', false, array_key_exists('orden', $aMail));
$media = fn (array ...$m) => $m;
$save = fn (int $id, string $name, array $m) => outcome(fn () => $controller->updateContact(body(['nombre' => $name, 'medios' => $m]), $id));
$keep = fn (array $c, array $changes = []) => $changes + ['id' => $c['id'], 'tipo' => $c['tipo'], 'valor' => $c['valor']];
check('correo inválido rechazado', 'validation:medios.1.valor', $save($aPhone['id'], 'Abraham Silva', $media($keep($aPhone), $keep($aMail, ['valor' => 'no-es-correo']))));
check('tipo inválido rechazado', 'validation:medios.0.tipo', $save($aPhone['id'], 'Abraham Silva', $media($keep($aPhone, ['tipo' => 'FAX']))));
check('teléfono nuevo con espacios rechazado', 'validation:medios.1.valor', $save($aPhone['id'], 'Abraham Silva', $media($keep($aPhone), ['tipo' => 'TELEFONO', 'valor' => '614 123 4567'])));
check('cambiar teléfono anterior a otro con espacios rechazado', 'validation:medios.0.valor', $save($aPhone['id'], 'Abraham Silva', $media($keep($aPhone, ['valor' => '55 4192 4142']))));
check('teléfono con letras rechazado', 'validation:medios.0.valor', $save($aPhone['id'], 'Abraham Silva', $media($keep($aPhone, ['valor' => '6141234567x']))));
check('teléfono corto rechazado', 'validation:medios.0.valor', $save($aPhone['id'], 'Abraham Silva', $media($keep($aPhone, ['valor' => '123']))));
check('contacto sin medios rechazado', 'validation:medios', $save($aPhone['id'], 'Abraham Silva', []));
check('valor repetido rechazado', 'validation:medios.2.valor', $save($aPhone['id'], 'Abraham Silva', $media($keep($aPhone), $keep($aMail), ['tipo' => 'CORREO', 'valor' => strtoupper($aMail['valor'])])));
$otherContact = array_values(array_filter($data['contactos'], fn ($c) => $c['vigente'] && $c['nombre'] !== 'Abraham Silva'))[0];
check('id de otro contacto → 409', 'http:409', $save($aPhone['id'], 'Abraham Silva', $media($keep($aPhone), ['id' => $otherContact['id'], 'tipo' => 'CORREO', 'valor' => 'x@example.com'])));
check('contacto inexistente → 404', 'http:404', outcome(fn () => $controller->deactivateContact(2147483647)));
$create = fn (array $payload) => outcome(fn () => $controller->createContact(body($payload)));
check('alta sin proveedor rechazada', 'validation:proveedor_id', $create(['nombre' => 'X', 'medios' => [['tipo' => 'TELEFONO', 'valor' => '6141234567']]]));
check('alta con correo inválido rechazada', 'validation:medios.0.valor', $create(['proveedor_id' => $bestel['id'], 'nombre' => 'X', 'medios' => [['tipo' => 'CORREO', 'valor' => 'a@b']]]));
check('alta con proveedor inexistente rechazada', 'validation:proveedor_id', $create(['proveedor_id' => 2147483647, 'nombre' => 'X', 'medios' => [['tipo' => 'TELEFONO', 'valor' => '6141234567']]]));
check('alta con id de medio rechazada', 'validation:medios.0.id', $create(['proveedor_id' => $bestel['id'], 'nombre' => 'X', 'medios' => [['id' => $aMail['id'], 'tipo' => 'CORREO', 'valor' => 'a@example.com']]]));
check('alta con teléfono con espacios rechazada', 'validation:medios.0.valor', $create(['proveedor_id' => $bestel['id'], 'nombre' => 'X', 'medios' => [['tipo' => 'TELEFONO', 'valor' => '614 999 0000']]]));
check('circuito inexistente → 404', 'http:404', outcome(fn () => $controller->deactivateCircuit(2147483647)));

// --- Un THROW del procedimiento se traduce a 422 y no deja transacción abierta (XACT_ABORT la revierte).
check('THROW 52313 → error de validación en cid', 'validation:cid', outcome(fn () => $write(fn () => app(App\Support\Database::class)->callProcedureOne('dbo.sp_MantenerCircuito', [
    'Accion' => 3, 'IdCircuito' => $other['id'], 'IdProveedor' => $other['proveedor_id'], 'Switch' => 'A', 'Enlace' => 'B', 'CapacidadMbps' => 1, 'CID' => $target['cid']]))));
check('sin transacción abierta tras el THROW', 0, $db->transactionLevel());
check('datos intactos tras el THROW', $before, $snapshot());

// --- Escrituras reales dentro de una transacción que se revierte.
$db->beginTransaction();
try {
    // Desactivar un enlace: solo ese circuito cambia; Bestel, los otros circuitos y los contactos siguen vigentes.
    check('desactivar circuito 26002-ETH-002', 'ok', outcome(fn () => $controller->deactivateCircuit($target['id'])));
    $after = $catalog();
    $afterCircuits = $byId($after['circuitos']);
    check('el circuito queda inactivo', false, $afterCircuits[$target['id']]['vigente']);
    check('sus datos se conservan', [$circuits[$target['id']]['cid'], $circuits[$target['id']]['enlace']], [$afterCircuits[$target['id']]['cid'], $afterCircuits[$target['id']]['enlace']]);
    check('los otros circuitos siguen vigentes', 3, count(array_filter($after['circuitos'], fn ($c) => $c['vigente'] && $c['id'] !== $target['id'])));
    check('Bestel sigue vigente', true, $byId($after['proveedores'])[$bestel['id']]['vigente']);
    check('los contactos no cambian', json_encode($data['contactos']), json_encode($after['contactos']));
    check('la asociación de NodeID se conserva', $node, $afterCircuits[$target['id']]['nodos'][0]);
    check('Incidentes deja de mostrar el NodeID 159', array_values(array_diff($allNodes, [159])), $incidentNodes($allNodes));
    check('repetir la baja → 409', 'http:409', outcome(fn () => $controller->deactivateCircuit($target['id'])));
    check('editar circuito inactivo → 409', 'http:409', outcome(fn () => $controller->updateCircuit($edit($target, ['enlace' => 'B', 'capacidad_mbps' => 10]), $target['id'])));

    // Actualizar circuito sin cambiar de nodo: la asociación se conserva y el switch se toma de Orion.
    $otherNode = $other['nodos'][0]['node_id'];
    $otherName = array_column($orionRows, 'Caption', 'NodeID')[$otherNode];
    check('actualizar circuito', 'ok', outcome(fn () => $controller->updateCircuit($edit($other, ['cid' => ' 26002-ETH-005 ',
        'enlace' => 'Delicias (prueba)', 'capacidad_mbps' => 200]), $other['id'])));
    $updated = $byId($catalog()['circuitos'])[$other['id']];
    check('enlace y switch de Orion guardados', ['26002-ETH-005', 'Delicias (prueba)', $otherName, 200],
        [$updated['cid'], $updated['enlace'], $updated['switch'], $updated['capacidad_mbps']]);
    check('mismo NodeID: misma asociación vigente', [[$other['nodos'][0]['id'], $otherNode, true]],
        array_map(fn ($n) => [$n['id'], $n['node_id'], $n['vigente']], $updated['nodos']));

    // Cambiar el nodo por uno CERT/WAN libre (171): la asociación anterior queda inactiva y el switch cambia.
    check('cambiar NodeID a 171', 'ok', outcome(fn () => $controller->updateCircuit($edit($other, ['node_id' => 171]), $other['id'])));
    $changed = $byId($catalog()['circuitos'])[$other['id']];
    check('switch actualizado con el nombre de Orion', 'Sw_Interno_Cuauhtémoc', $changed['switch']);
    check('solo el NodeID 171 queda vigente', [171], array_column(array_filter($changed['nodos'], fn ($n) => $n['vigente']), 'node_id'));
    check('la asociación anterior se conserva inactiva', true, in_array([$otherNode, false], array_map(fn ($n) => [$n['node_id'], $n['vigente']], $changed['nodos']), true));
    check('Incidentes muestra el circuito con el NodeID 171', [171], $incidentNodes([171]));
    check('Incidentes ya no lo muestra con el NodeID anterior', [], $incidentNodes([$otherNode]));

    // Volver al nodo original reutiliza su fila (sin duplicar asociaciones).
    check('regresar al NodeID original', 'ok', outcome(fn () => $controller->updateCircuit($edit($other, ['node_id' => $otherNode]), $other['id'])));
    $restored = $byId($catalog()['circuitos'])[$other['id']];
    check('reactiva la fila original', [[$other['nodos'][0]['id'], $otherNode]],
        array_map(fn ($n) => [$n['id'], $n['node_id']], array_values(array_filter($restored['nodos'], fn ($n) => $n['vigente']))));
    check('sin filas duplicadas por NodeID', count(array_unique(array_column($restored['nodos'], 'node_id'))), count($restored['nodos']));
    check('switch original restablecido', $otherName, $restored['switch']);

    // El NodeID de un circuito inactivo (159 de 26002-ETH-002, desactivado arriba) sí puede reasignarse.
    check('NodeID de circuito inactivo se puede asignar', 'ok', outcome(fn () => $controller->updateCircuit($edit($other, ['node_id' => 159]), $other['id'])));

    // Contactos: el orden de escalamiento ya no se pide; se conserva al editar y se deriva al agregar.
    $orders = fn (): array => array_map('intval', array_column($db->select('SELECT IdContacto, OrdenEscalamiento FROM dbo.catdContactosProveedor'), 'OrdenEscalamiento', 'IdContacto'));
    $ordersBefore = $orders();
    check('editar nombre conservando teléfono anterior y cambiando correo', 'ok', $save($aMail['id'], 'Abraham Silva Ruiz', $media($keep($aPhone), $keep($aMail, ['valor' => 'escalamiento@example.com']))));
    $rows = $byId($catalog()['contactos']);
    check('teléfono anterior intacto y renombrado', [$aPhone['valor'], 'Abraham Silva Ruiz'], [$rows[$aPhone['id']]['valor'], $rows[$aPhone['id']]['nombre']]);
    check('correo actualizado en el mismo contacto', ['escalamiento@example.com', 'Abraham Silva Ruiz'], [$rows[$aMail['id']]['valor'], $rows[$aMail['id']]['nombre']]);
    check('la edición conserva el orden de escalamiento', $ordersBefore, $orders());

    check('quitar correo, cambiar teléfono y agregar otro', 'ok', $save($aPhone['id'], 'Abraham Silva Ruiz',
        $media($keep($aPhone, ['valor' => '6141234567']), ['tipo' => 'TELEFONO', 'valor' => '6147654321'])));
    $after = $mediaOf($catalog()['contactos'], 'Abraham Silva Ruiz');
    check('el contacto queda con dos teléfonos', ['6141234567', '6147654321'], array_column($after, 'valor'));
    check('el correo quitado queda inactivo', false, $byId($catalog()['contactos'])[$aMail['id']]['vigente']);
    check('el teléfono agregado hereda el orden del contacto', $ordersBefore[$aPhone['id']], $orders()[end($after)['id']]);

    check('reemplazar todos los medios conserva el orden', 'ok', $save($aPhone['id'], 'Abraham Silva Ruiz', $media(['tipo' => 'CORREO', 'valor' => 'nuevo@example.com'])));
    $replaced = $mediaOf($catalog()['contactos'], 'Abraham Silva Ruiz');
    check('solo queda el correo nuevo', ['nuevo@example.com'], array_column($replaced, 'valor'));
    check('con el orden original del contacto', $ordersBefore[$aPhone['id']], $orders()[$replaced[0]['id']]);

    check('alta de contacto con teléfono y correo', 'ok', $create(['proveedor_id' => $bestel['id'], 'nombre' => ' Contacto de prueba ',
        'medios' => [['tipo' => 'TELEFONO', 'valor' => '6149990000'], ['tipo' => 'CORREO', 'valor' => 'prueba@example.com']]]));
    $new = $mediaOf($catalog()['contactos'], 'Contacto de prueba');
    check('alta visible con sus dos medios y nombre recortado', [['TELEFONO', '6149990000'], ['CORREO', 'prueba@example.com']],
        array_map(fn ($c) => [$c['tipo'], $c['valor']], $new));
    $bestelOrders = array_map(fn ($c) => $ordersBefore[$c['id']], array_filter($data['contactos'], fn ($c) => $c['proveedor_id'] === $bestel['id'] && $c['vigente']));
    check('contacto nuevo después de los existentes, mismo orden en sus medios', [max($bestelOrders) + 1, max($bestelOrders) + 1], array_map(fn ($c) => $orders()[$c['id']], $new));
    check('los órdenes existentes no cambian', $ordersBefore, array_intersect_key($orders(), $ordersBefore));

    // Desactivar: todo el contacto (todos sus medios vigentes) y nada más.
    $contactToDeactivate = $new;
    $activeBefore = array_keys(array_filter($byId($catalog()['contactos']), fn ($c) => $c['vigente']));
    check('desactivar contacto completo', 'ok', outcome(fn () => $controller->deactivateContact($contactToDeactivate[0]['id'])));
    $activeAfter = array_keys(array_filter($byId($catalog()['contactos']), fn ($c) => $c['vigente']));
    check('se desactivan todos sus medios y solo esos', array_column($contactToDeactivate, 'id'), array_values(array_diff($activeBefore, $activeAfter)));
    check('ningún medio se reactiva', [], array_values(array_diff($activeAfter, $activeBefore)));
    check('desactivar contacto inactivo → 409', 'http:409', outcome(fn () => $controller->deactivateContact($contactToDeactivate[1]['id'])));
    check('editar contacto inactivo → 409', 'http:409', $save($contactToDeactivate[0]['id'], 'Contacto de prueba', $media($keep($contactToDeactivate[0]))));
    check('reactivar contacto completo', 'ok', outcome(fn () => $controller->reactivateContact($contactToDeactivate[0]['id'])));
    $activeRestored = array_keys(array_filter($byId($catalog()['contactos']), fn ($c) => $c['vigente']));
    check('se restauran sus medios y solo esos', $activeBefore, $activeRestored);
    check('reactivar contacto activo → 409', 'http:409', outcome(fn () => $controller->reactivateContact($contactToDeactivate[1]['id'])));
    check('Bestel sigue vigente al final', true, $byId($catalog()['proveedores'])[$bestel['id']]['vigente']);
} finally {
    $db->rollBack();
}
check('ROLLBACK: datos idénticos a los originales', $before, $snapshot());

echo $failures ? "\n{$failures} prueba(s) fallaron.\n" : "\nTodas las pruebas pasaron.\n";
exit($failures ? 1 : 0);
