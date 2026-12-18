<?php

/**
 * Essential roles and permissions: at least one active administrator must remain, the ADMINISTRADOR role cannot be
 * deactivated while it has users, and permission keys checked by the code cannot be renamed.
 *
 * The catalog tables live in a temporary SQLite file attached as schema "dbo"; sp_catcUsuarios is simulated over them.
 * sp_getapplock only exists in SQL Server: the test double records that the lock is taken before the row is read.
 */

declare(strict_types=1);

require __DIR__.'/bootstrap.php';

use App\Modulos\Catalogos\Referencias\GuardiaAdministradores;
use App\Modulos\Catalogos\Usuarios\Modelos\Permiso;
use App\Modulos\Catalogos\Usuarios\PermisoService;
use Illuminate\Support\Facades\DB;

final class Registro
{
    public static array $events = [];
}

final class GuardiaPrueba extends GuardiaAdministradores
{
    public function lock(): void
    {
        Registro::$events[] = 'lock';
    }
}

/** sp_catcUsuarios (actions 2, 3, 4, 5) over the SQLite tables. */
final class BaseCatalogos extends FakeBaseDatos
{
    public array $permisos = [1 => ['USUARIO_LECTURA', 'Consulta'], 2 => ['USUARIO_LDAP_CONSULTAR', 'LDAP'], 3 => ['REPORTE_EXTRA', 'Extra']];

    /** sp_catcTiposUsuarios over SQLite (5: find, 2: deactivate); sp_catcPermisos in memory (3, 5, 7). */
    private function catalog(string $procedure, array $p): array
    {
        Registro::$events[] = $procedure.':'.$p['Accion'];
        if ($procedure === 'dbo.sp_catcTiposUsuarios') {
            $table = DB::connection('sqlsrv')->table('dbo.catcTiposUsuarios');
            if ($p['Accion'] === 2) {
                return [['FilasAfectadas' => $table->where('IdTipoUsuario', $p['IdTipoUsuario'])->update(['Vigente' => 0])]];
            }
            $row = $table->where('IdTipoUsuario', $p['IdTipoUsuario'])->first();

            return $row ? [(array) $row] : [];
        }
        $row = fn (int $id) => ['IdPermiso' => $id, 'Clave' => $this->permisos[$id][0], 'Descripcion' => $this->permisos[$id][1], 'Vigente' => 1];
        switch ($p['Accion']) {
            case 5:
                return isset($this->permisos[$p['IdPermiso']]) ? [$row($p['IdPermiso'])] : [];
            case 7:
                foreach ($this->permisos as $id => [$clave]) {
                    if ($clave === $p['Clave']) return [$row($id)];
                }

                return [];
            case 3:
                $this->permisos[$p['IdPermiso']] = [$p['Clave'], $p['Descripcion']];

                return [['FilasAfectadas' => 1]];
        }
        throw new RuntimeException('Acción no simulada');
    }

    public function callProcedureAll(string $procedure, array $parameters = []): array
    {
        if ($procedure === 'dbo.sp_catcTiposUsuarios' || $procedure === 'dbo.sp_catcPermisos') {
            return $this->catalog($procedure, $parameters);
        }
        if ($procedure !== 'dbo.sp_catcUsuarios' || ! in_array($parameters['Accion'] ?? null, [2, 3, 4, 5], true)) {
            return parent::callProcedureAll($procedure, $parameters);
        }
        $table = DB::connection('sqlsrv')->table('dbo.catcUsuarios');
        $row = fn (int $id) => array_map(fn ($v) => $v, (array) DB::connection('sqlsrv')->table('dbo.catcUsuarios')->where('IdUsuario', $id)->first());
        switch ($parameters['Accion']) {
            case 4:
                return array_map(fn ($r) => (array) $r, $table->get()->all());
            case 5:
                Registro::$events[] = 'read';
                $found = $table->where('IdUsuario', $parameters['IdUsuario'])->first();

                return $found ? [(array) $found] : [];
            case 2:
                $table->where('IdUsuario', $parameters['IdUsuario'])->update(['Vigente' => 0]);

                return [];
            case 3:
                $values = array_diff_key($parameters, ['Accion' => 1, 'IdUsuario' => 1]);
                $affected = $table->where('IdUsuario', $parameters['IdUsuario'])->update($values);

                return [['FilasAfectadas' => $affected] + $row($parameters['IdUsuario'])];
        }
        throw new RuntimeException('Acción no simulada');
    }
}

function catalogWorld(array $users): CookieJar
{
    resetWorld();
    FakeBaseDatos::$instance = new BaseCatalogos;
    $file = T::$storage.'/catalogos.sqlite';
    touch($file);
    touch(T::$storage.'/dbo.sqlite');
    T::$config = ['database.connections.sqlsrv' => ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => false]];
    T::$setup = function ($app) {
        DB::connection('sqlsrv')->statement("ATTACH DATABASE '".str_replace("'", "''", T::$storage.'/dbo.sqlite')."' AS dbo");
        $app->instance(GuardiaAdministradores::class, new GuardiaPrueba);
    };
    $app = T::boot();
    $db = DB::connection('sqlsrv');
    $db->statement('CREATE TABLE dbo.catcTiposUsuarios (IdTipoUsuario INTEGER PRIMARY KEY, Descripcion TEXT, Vigente INTEGER, NombreVisible TEXT)');
    $db->statement('CREATE TABLE dbo.catcUsuarios (IdUsuario INTEGER PRIMARY KEY, IdTipoUsuario INTEGER, No_Empleado INTEGER, Nombre TEXT, Primer_Apellido TEXT, Segundo_Apellido TEXT, Email TEXT, Intentos INTEGER, Bloqueado INTEGER, Uid TEXT, Fecha_Alta TEXT, UltimoAcceso TEXT, UltimaIP TEXT, UltimoHost TEXT, Vigente INTEGER)');
    $db->table('dbo.catcTiposUsuarios')->insert([['IdTipoUsuario' => 1, 'Descripcion' => 'ADMINISTRADOR', 'Vigente' => 1, 'NombreVisible' => null], ['IdTipoUsuario' => 2, 'Descripcion' => 'LECTURA', 'Vigente' => 1, 'NombreVisible' => null]]);
    foreach ($users as $id => [$uid, $type, $active, $blocked]) {
        $db->table('dbo.catcUsuarios')->insert(['IdUsuario' => $id, 'IdTipoUsuario' => $type, 'No_Empleado' => $id, 'Nombre' => 'Prueba', 'Primer_Apellido' => 'Ficticia',
            'Segundo_Apellido' => '', 'Email' => "$uid@prueba.invalid", 'Intentos' => 0, 'Bloqueado' => $blocked, 'Uid' => $uid, 'Fecha_Alta' => '2026-01-01 00:00:00', 'Vigente' => $active]);
        FakeBaseDatos::$instance->addUser($uid, $id, $type === 1 ? 'ADMINISTRADOR' : 'LECTURA', ['Vigente' => $active, 'Bloqueado' => $blocked]);
    }
    FakeDirectory::$instance->users = array_map(fn () => ['password' => 'CLAVE-FICTICIA', 'group' => true], array_column($users, 0, 0));
    $jar = new CookieJar;
    T::ok(login('admina', 'CLAVE-FICTICIA', $jar)->getStatusCode() === 200, 'sesión de admina iniciada');
    Registro::$events = [];

    return $jar;
}

function userPayload(string $uid, int $type): array
{
    return ['uid' => $uid, 'tipo_usuario' => $type, 'no_empleado' => 9, 'nombre' => 'Prueba', 'primer_apellido' => 'Ficticia', 'email' => "$uid@prueba.invalid"];
}

function vigente(int $id): int
{
    return (int) DB::connection('sqlsrv')->table('dbo.catcUsuarios')->where('IdUsuario', $id)->value('Vigente');
}

T::section('Último administrador: desactivar');
// adminb is the only other administrator able to sign in (adminc is blocked, admind is not vigente).
$jar = catalogWorld([1 => ['admina', 1, 1, 0], 2 => ['adminb', 1, 1, 0], 3 => ['adminc', 1, 1, 1], 4 => ['admind', 1, 0, 0], 5 => ['lector', 2, 1, 0]]);
$r = T::http('POST', '/api/v1/catalogos/usuarios/5/desactivar', [], $jar);
T::ok($r->getStatusCode() === 200 && vigente(5) === 0, 'normal: desactivar a un lector → 200');
$r = T::http('POST', '/api/v1/catalogos/usuarios/1/desactivar', [], $jar);
T::ok($r->getStatusCode() === 409 && vigente(1) === 1, 'protección existente: no puedes desactivar tu propia cuenta → 409');

$jar = catalogWorld([1 => ['admina', 1, 1, 0], 2 => ['adminb', 1, 1, 0], 3 => ['adminc', 1, 1, 1]]);
$r = T::http('POST', '/api/v1/catalogos/usuarios/2/desactivar', [], $jar);
T::ok($r->getStatusCode() === 200 && vigente(2) === 0, 'con otro administrador activo (admina) se puede desactivar a adminb');
T::ok(array_slice(Registro::$events, 0, 2) === ['lock', 'read'], 'el bloqueo se toma antes de leer el usuario');

// adminb (in another worker) tries to deactivate admina, the last active administrator.
DB::connection('sqlsrv')->table('dbo.catcUsuarios')->where('IdUsuario', 2)->update(['Vigente' => 1]);
DB::connection('sqlsrv')->table('dbo.catcUsuarios')->where('IdUsuario', 1)->update(['Bloqueado' => 1]);
$r = T::http('POST', '/api/v1/catalogos/usuarios/2/desactivar', [], $jar);
T::ok($r->getStatusCode() === 409 && vigente(2) === 1, 'si el único otro administrador está bloqueado, adminb no se puede desactivar → 409');
T::ok(str_contains((string) $r->getContent(), 'al menos un administrador'), 'mensaje claro');

T::section('Último administrador: cambiar de rol');
$jar = catalogWorld([1 => ['admina', 1, 1, 0], 2 => ['adminb', 1, 1, 0], 5 => ['lector', 2, 1, 0]]);
$r = T::http('PUT', '/api/v1/catalogos/usuarios/2', userPayload('adminb', 2), $jar);
T::ok($r->getStatusCode() === 200, 'con otro administrador, adminb pasa a LECTURA → 200');
$r = T::http('PUT', '/api/v1/catalogos/usuarios/5', userPayload('lector', 1), $jar);
T::ok($r->getStatusCode() === 200, 'promover a un lector → 200');
DB::connection('sqlsrv')->table('dbo.catcUsuarios')->where('IdUsuario', 5)->update(['IdTipoUsuario' => 2]);
DB::connection('sqlsrv')->table('dbo.catcUsuarios')->where('IdUsuario', 2)->update(['IdTipoUsuario' => 1]);
DB::connection('sqlsrv')->table('dbo.catcUsuarios')->where('IdUsuario', 1)->update(['Vigente' => 0]);
$r = T::http('PUT', '/api/v1/catalogos/usuarios/2', userPayload('adminb', 2), $jar);
T::ok($r->getStatusCode() === 409 && (int) DB::connection('sqlsrv')->table('dbo.catcUsuarios')->where('IdUsuario', 2)->value('IdTipoUsuario') === 1,
    'quitar el rol al último administrador → 409, sin cambios');
$r = T::http('PUT', '/api/v1/catalogos/usuarios/2', ['email' => 'nuevo@prueba.invalid'] + userPayload('adminb', 1), $jar);
T::ok($r->getStatusCode() === 200, 'editar otros datos del último administrador sigue permitido');

T::section('Rol ADMINISTRADOR (protección existente: rol con usuarios vigentes)');
$jar = catalogWorld([1 => ['admina', 1, 1, 0], 5 => ['lector', 2, 1, 0]]);
$r = T::http('POST', '/api/v1/catalogos/tipos-usuarios/1/desactivar', [], $jar);
$type = fn (int $id) => (int) DB::connection('sqlsrv')->table('dbo.catcTiposUsuarios')->where('IdTipoUsuario', $id)->value('Vigente');
T::ok($r->getStatusCode() === 409 && $type(1) === 1 && ! in_array('dbo.sp_catcTiposUsuarios:2', Registro::$events, true),
    'desactivar ADMINISTRADOR mientras el propio administrador está vigente → 409 (ya existía)');

T::section('Claves de permiso que usa el código');
$jar = catalogWorld([1 => ['admina', 1, 1, 0]]);
$keys = fn () => array_column(FakeBaseDatos::$instance->permisos, 0);
$r = T::http('PUT', '/api/v1/catalogos/permisos/1', ['clave' => 'LECTURA_GENERAL', 'descripcion' => 'Consulta'], $jar);
T::ok($r->getStatusCode() === 409 && $keys()[0] === 'USUARIO_LECTURA', 'renombrar USUARIO_LECTURA → 409, sin cambios');
$r = T::http('PUT', '/api/v1/catalogos/permisos/2', ['clave' => 'otra_clave', 'descripcion' => 'LDAP'], $jar);
T::ok($r->getStatusCode() === 409 && $keys()[1] === 'USUARIO_LDAP_CONSULTAR', 'renombrar USUARIO_LDAP_CONSULTAR → 409, sin cambios');
$r = T::http('PUT', '/api/v1/catalogos/permisos/1', ['clave' => ' usuario_lectura ', 'descripcion' => 'Consulta general'], $jar);
T::ok($r->getStatusCode() === 200 && FakeBaseDatos::$instance->permisos[1] === ['USUARIO_LECTURA', 'CONSULTA GENERAL'], 'cambiar solo la descripción de USUARIO_LECTURA → 200');
$r = T::http('PUT', '/api/v1/catalogos/permisos/3', ['clave' => 'REPORTE_OTRO', 'descripcion' => 'Extra'], $jar);
T::ok($r->getStatusCode() === 200 && $keys()[2] === 'REPORTE_OTRO', 'renombrar un permiso que el código no usa → 200');
