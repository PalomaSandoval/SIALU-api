<?php

/**
 * Nombre visible de los roles (catcTiposUsuarios.NombreVisible, migración 043). PHP plano: sale con 1 si algo falla.
 *
 *   php tests/Catalogos/RoleDisplayNameTest.php
 *
 * Todo ocurre dentro de una transacción que se revierte al final: si 043 aún no está aplicada, se aplica dentro de
 * esa misma transacción. Las peticiones HTTP se atienden en este mismo proceso y con la misma conexión, así que ven
 * los cambios no confirmados. La sesión (con token CSRF) se simula en memoria, como en tests/Auth/ReadOnlyRoleTest.php.
 *
 * Comprueba que cambiar NombreVisible no altera Descripcion (clave técnica), las asignaciones de permisos ni el
 * acceso de ADMINISTRADOR y CONSULTA, y que la interfaz recibe NombreVisible con Descripcion como respaldo.
 */

use App\Models\UserRole;
use App\Repositories\AuthorizationRepository;
use App\Repositories\UsuarioRepository;
use Illuminate\Foundation\Testing\Concerns\InteractsWithSession;
use Illuminate\Foundation\Testing\Concerns\MakesHttpRequests;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['session.driver' => 'array', 'security.login.throttle_enabled' => false]);

$failures = 0;
function check(string $name, mixed $expected, mixed $actual): void
{
    global $failures;
    $ok = $expected === $actual;
    $failures += $ok ? 0 : 1;
    echo ($ok ? 'OK   ' : 'FAIL ').$name.($ok ? '' : ' — esperado '.var_export($expected, true).', obtenido '.var_export($actual, true))."\n";
}

/** Cliente HTTP en proceso que comparte la aplicación (y la transacción abierta) de esta prueba. */
function client(string $role, int $idTipoUsuario): object
{
    global $app;
    $client = new class
    {
        use InteractsWithSession, MakesHttpRequests;

        public $app;
    };
    $client->app = $app;
    $client->withSession(['_token' => 'prueba-csrf', 'auth' => [
        'authenticated' => true,
        'user' => ['IdUsuario' => 0, 'IdTipoUsuario' => $idTipoUsuario, 'TipoUsuario' => $role, 'uid' => 'prueba'],
        'session_record_id' => 1, 'started_at' => time(), 'last_activity' => time(), 'regenerated_at' => time(),
    ]]);

    return $client;
}
function call(string $role, int $idTipoUsuario, string $method, string $uri, array $body = []): Illuminate\Testing\TestResponse
{
    // Cada petición parte de una autorización sin caché (el servicio es scoped a la petición).
    app()->forgetScopedInstances();

    return client($role, $idTipoUsuario)->json($method, '/api/v1'.$uri, $body, ['X-CSRF-TOKEN' => 'prueba-csrf']);
}

$db = DB::connection('sqlsrv');
$roles = fn () => collect($db->select('SELECT IdTipoUsuario, Descripcion, Vigente FROM dbo.catcTiposUsuarios ORDER BY IdTipoUsuario'))
    ->map(fn ($r) => (array) $r)->all();
$assignments = fn () => collect($db->select('SELECT IdTipoUsuarioPermiso, IdTipoUsuario, IdPermiso, Vigente FROM dbo.catdTiposUsuariosPermisos ORDER BY IdTipoUsuarioPermiso'))
    ->map(fn ($r) => (array) $r)->all();
$permissions = fn (int $id) => $app->make(AuthorizationRepository::class)->permissionsByTipoUsuario($id);
$userOf = fn (int $idTipoUsuario) => $db->table('dbo.catcUsuarios')->where('IdTipoUsuario', $idTipoUsuario)->orderBy('IdUsuario')->value('Uid');

$db->beginTransaction();
try {
    if ($db->getSchemaBuilder()->hasColumn('catcTiposUsuarios', 'NombreVisible')) {
        echo "043 ya aplicada: se prueba sobre el esquema actual.\n";
    } else {
        foreach (preg_split('/^\s*GO\s*$/mi', file_get_contents(__DIR__.'/../../database/migrations/043_nombre_visible_tipos_usuarios.sql')) as $batch) {
            if (trim($batch) !== '') {
                $db->unprepared($batch);
            }
        }
        echo "043 aplicada dentro de la transacción de prueba (se revierte al final).\n";
        check('043 inicializa NombreVisible = Descripcion', 0, (int) $db->selectOne(
            'SELECT COUNT(*) AS n FROM dbo.catcTiposUsuarios WHERE NombreVisible IS NULL OR NombreVisible <> Descripcion')->n);
    }

    $rolesBefore = $roles();
    $assignmentsBefore = $assignments();
    $permissionsBefore = [1 => $permissions(1), 2 => $permissions(2)];
    check('las claves técnicas son ADMINISTRADOR y CONSULTA', ['ADMINISTRADOR', 'CONSULTA'], array_column($rolesBefore, 'Descripcion'));

    // --- Edición del nombre visible (ADMINISTRADOR).
    $response = call('ADMINISTRADOR', 1, 'PUT', '/catalogos/tipos-usuarios/2', ['nombre_visible' => '  Consulta   operativa ']);
    check('PUT nombre_visible de CONSULTA → 200', 200, $response->getStatusCode());
    check('la respuesta conserva Descripcion = CONSULTA', 'CONSULTA', $response->json('data.Descripcion'));
    check('la respuesta trae el nombre visible normalizado', 'Consulta operativa', $response->json('data.NombreVisible'));
    check('PUT nombre_visible de ADMINISTRADOR → 200', 200,
        call('ADMINISTRADOR', 1, 'PUT', '/catalogos/tipos-usuarios/1', ['nombre_visible' => 'Administración del sistema'])->getStatusCode());
    check('PUT con la misma clave técnica → 200', 200,
        call('ADMINISTRADOR', 1, 'PUT', '/catalogos/tipos-usuarios/2', ['nombre_visible' => 'Consulta operativa', 'descripcion' => 'consulta'])->getStatusCode());
    check('PUT que intenta cambiar la clave técnica → 409', 409,
        call('ADMINISTRADOR', 1, 'PUT', '/catalogos/tipos-usuarios/2', ['nombre_visible' => 'Otro', 'descripcion' => 'LECTOR'])->getStatusCode());
    check('PUT sin nombre_visible → 422', 422, call('ADMINISTRADOR', 1, 'PUT', '/catalogos/tipos-usuarios/2', [])->getStatusCode());
    check('PUT con nombre visible de otro rol → 422', 422,
        call('ADMINISTRADOR', 1, 'PUT', '/catalogos/tipos-usuarios/2', ['nombre_visible' => 'ADMINISTRACIÓN DEL SISTEMA'])->getStatusCode());

    // --- Nada de lo que decide el acceso cambió.
    check('Descripcion y Vigente sin cambios', $rolesBefore, $roles());
    check('asignaciones de permisos sin cambios', $assignmentsBefore, $assignments());
    check('permisos efectivos de ADMINISTRADOR sin cambios', $permissionsBefore[1], $permissions(1));
    check('permisos efectivos de CONSULTA sin cambios', $permissionsBefore[2], $permissions(2));
    foreach ([1 => UserRole::ADMINISTRATOR, 2 => UserRole::READ_ONLY] as $id => $key) {
        $uid = $userOf($id);
        if ($uid === null) {
            echo "--   sin usuario con IdTipoUsuario $id: se omite la comprobación de inicio de sesión.\n";
            continue;
        }
        // El inicio de sesión guarda en la sesión el rol que devuelve sp_catcUsuarios (acción 7): la clave técnica.
        check("el inicio de sesión sigue entregando la clave $key", $key, $app->make(UsuarioRepository::class)->findByUid($uid)?->tipoUsuario());
    }

    // --- Listados: se muestra NombreVisible.
    $list = call('ADMINISTRADOR', 1, 'GET', '/catalogos/tipos-usuarios');
    check('GET tipos-usuarios → 200', 200, $list->getStatusCode());
    check('el listado de roles trae los nombres visibles', ['Administración del sistema', 'Consulta operativa'], array_column($list->json('data'), 'NombreVisible'));
    check('el listado de roles conserva las claves técnicas', ['ADMINISTRADOR', 'CONSULTA'], array_column($list->json('data'), 'Descripcion'));
    check('GET tipos-usuarios/vigentes trae NombreVisible', true,
        in_array('Consulta operativa', array_column(call('ADMINISTRADOR', 1, 'GET', '/catalogos/tipos-usuarios/vigentes')->json('data') ?? [], 'NombreVisible'), true));
    $users = call('ADMINISTRADOR', 1, 'GET', '/catalogos/usuarios');
    check('GET /catalogos/usuarios → 200', 200, $users->getStatusCode());
    $usersByRole = fn ($response) => collect($response->json('data'))->mapWithKeys(fn ($u) => [$u['tipo_usuario'] => $u['rol']])->sortKeys()->all();
    check('/catalogos/usuarios muestra el nombre visible del rol', array_filter([
        1 => $userOf(1) ? 'Administración del sistema' : null, 2 => $userOf(2) ? 'Consulta operativa' : null,
    ]), $usersByRole($users));

    // --- Respaldo: sin nombre visible se muestra la clave técnica.
    $db->update('UPDATE dbo.catcTiposUsuarios SET NombreVisible = NULL WHERE IdTipoUsuario = 2');
    $db->update("UPDATE dbo.catcTiposUsuarios SET NombreVisible = '  ' WHERE IdTipoUsuario = 1");
    check('sin nombre visible, el listado de roles usa Descripcion', ['ADMINISTRADOR', 'CONSULTA'],
        array_column(call('ADMINISTRADOR', 1, 'GET', '/catalogos/tipos-usuarios')->json('data'), 'NombreVisible'));
    check('sin nombre visible, /catalogos/usuarios usa Descripcion', array_filter([
        1 => $userOf(1) ? 'ADMINISTRADOR' : null, 2 => $userOf(2) ? 'CONSULTA' : null,
    ]), $usersByRole(call('ADMINISTRADOR', 1, 'GET', '/catalogos/usuarios')));

    // --- Alta: clave técnica en mayúsculas; el nombre visible es opcional.
    $created = call('ADMINISTRADOR', 1, 'POST', '/catalogos/tipos-usuarios', ['descripcion' => 'prueba_rol', 'nombre_visible' => 'Rol de prueba']);
    check('POST con nombre visible → 201', 201, $created->getStatusCode());
    check('alta: clave técnica normalizada', 'PRUEBA_ROL', $created->json('data.Descripcion'));
    check('alta: nombre visible capturado', 'Rol de prueba', $created->json('data.NombreVisible'));
    $fallback = call('ADMINISTRADOR', 1, 'POST', '/catalogos/tipos-usuarios', ['descripcion' => 'prueba_rol_2']);
    check('POST sin nombre visible → 201', 201, $fallback->getStatusCode());
    check('alta sin nombre visible usa la clave', 'PRUEBA_ROL_2', $fallback->json('data.NombreVisible'));

    // --- Acceso con nombres visibles cambiados.
    call('ADMINISTRADOR', 1, 'PUT', '/catalogos/tipos-usuarios/2', ['nombre_visible' => 'Lectura']);
    call('ADMINISTRADOR', 1, 'PUT', '/catalogos/tipos-usuarios/1', ['nombre_visible' => 'Admin']);
    check('CONSULTA GET /consultas/eventos → 200', 200, call('CONSULTA', 2, 'GET', '/consultas/eventos')->getStatusCode());
    check('CONSULTA GET /fuentes-navegacion → 200', 200, call('CONSULTA', 2, 'GET', '/fuentes-navegacion')->getStatusCode());
    foreach (['/catalogos/tipos-usuarios', '/catalogos/usuarios', '/catalogos/tipos-usuarios-permisos', '/catalogos/fuentes'] as $uri) {
        check("CONSULTA GET $uri → 403", 403, call('CONSULTA', 2, 'GET', $uri)->getStatusCode());
    }
    check('CONSULTA PUT tipos-usuarios → 403', 403, call('CONSULTA', 2, 'PUT', '/catalogos/tipos-usuarios/2', ['nombre_visible' => 'X'])->getStatusCode());
    // Una sesión que llevara el nombre visible en lugar de la clave no obtiene acceso.
    check('rol "Lectura" (nombre visible) no consulta eventos', 403, call('Lectura', 2, 'GET', '/consultas/eventos')->getStatusCode());
    check('rol "Admin" (nombre visible) no administra catálogos', 403, call('Admin', 1, 'GET', '/catalogos/tipos-usuarios')->getStatusCode());
    check('ADMINISTRADOR GET /consultas/eventos → 200', 200, call('ADMINISTRADOR', 1, 'GET', '/consultas/eventos')->getStatusCode());
    check('ADMINISTRADOR GET /catalogos/tipos-usuarios-permisos → 200', 200, call('ADMINISTRADOR', 1, 'GET', '/catalogos/tipos-usuarios-permisos')->getStatusCode());
    check('al final, Descripcion de los roles existentes sin cambios', array_column($rolesBefore, 'Descripcion'),
        array_column(array_slice($roles(), 0, count($rolesBefore)), 'Descripcion'));
    check('al final, asignaciones de permisos sin cambios', $assignmentsBefore, $assignments());
} finally {
    while ($db->transactionLevel() > 0) {
        $db->rollBack();
    }
    echo "Transacción revertida.\n";
}

echo $failures ? "\n$failures prueba(s) fallida(s).\n" : "\nTodas las pruebas pasaron.\n";
exit($failures ? 1 : 0);
