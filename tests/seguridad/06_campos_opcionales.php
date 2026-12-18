<?php

/**
 * Optional fields on update, same rule in every catalog: omitted → the stored value is kept; explicit null or ""
 * (ConvertEmptyStringsToNull) → cleared. Covers the reference catalogs (areas), campus and asset identifiers
 * (FechaFin: an omitted end date must not reopen a closed interval). Tables live in a temporary SQLite file.
 */

declare(strict_types=1);

require __DIR__.'/bootstrap.php';

use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\DB;

/** sp_catcAreas / sp_catcCampus (3 update, 4 list, 5 find) over SQLite. */
final class BaseOpcionales extends FakeBaseDatos
{
    private const TABLES = ['dbo.sp_catcAreas' => ['dbo.catcAreas', 'IdArea'], 'dbo.sp_catcCampus' => ['dbo.catcCampus', 'IdCampus']];

    public function callProcedureAll(string $procedure, array $parameters = []): array
    {
        if (! isset(self::TABLES[$procedure])) {
            return parent::callProcedureAll($procedure, $parameters);
        }
        [$table, $key] = self::TABLES[$procedure];
        $query = fn () => DB::connection('sqlsrv')->table($table);
        switch ($parameters['Accion']) {
            case 4:
                return array_map(fn ($r) => (array) $r, $query()->get()->all());
            case 5:
                $row = $query()->where($key, $parameters[$key])->first();

                return $row ? [(array) $row] : [];
            case 3:
                $values = array_diff_key($parameters, ['Accion' => 1, $key => 1]);

                return [['FilasAfectadas' => $query()->where($key, $parameters[$key])->update($values)]];
        }
        throw new RuntimeException('Acción no simulada');
    }
}

function optionalWorld(): CookieJar
{
    resetWorld();
    FakeBaseDatos::$instance = new BaseOpcionales;
    $file = T::$storage.'/principal.sqlite';
    touch($file);
    touch(T::$storage.'/dbo.sqlite');
    T::$config = ['database.connections.sqlsrv' => ['driver' => 'sqlsrv-prueba', 'database' => $file, 'prefix' => '']];
    T::$setup = function ($app) {
        // SQLite connection that answers sp_getapplock (SQL Server only) as granted.
        $app['db']->extend('sqlsrv', function ($config) {
            $pdo = new PDO('sqlite:'.$config['database']);
            $pdo->exec("ATTACH DATABASE '".str_replace("'", "''", T::$storage.'/dbo.sqlite')."' AS dbo");

            return new class($pdo, '', '', $config) extends SQLiteConnection
            {
                public function selectOne($query, $bindings = [], $useReadPdo = true)
                {
                    return str_contains($query, 'sp_getapplock') ? (object) ['result' => 0] : parent::selectOne($query, $bindings, $useReadPdo);
                }
            };
        });
    };
    T::boot();
    $db = DB::connection('sqlsrv');
    foreach ([
        'CREATE TABLE dbo.catcAreas (IdArea INTEGER PRIMARY KEY, Nombre TEXT, Descripcion TEXT, Vigente INTEGER)',
        'CREATE TABLE dbo.catcCampus (IdCampus INTEGER PRIMARY KEY, Nombre TEXT, Descripcion TEXT, Vigente INTEGER)',
        'CREATE TABLE dbo.catcFuentes (IdFuente INTEGER PRIMARY KEY, Vigente INTEGER)',
        'CREATE TABLE dbo.catdActivos (IdActivo INTEGER PRIMARY KEY, Vigente INTEGER)',
        'CREATE TABLE dbo.catdActivoIdentificadorFuente (IdActivoIdentificador INTEGER PRIMARY KEY, IdActivo INTEGER, IdFuente INTEGER, TipoIdentificador TEXT, ValorIdentificador TEXT, FechaInicio TEXT, FechaFin TEXT, Vigente INTEGER)',
    ] as $sql) {
        $db->statement($sql);
    }
    $db->table('dbo.catcAreas')->insert(['IdArea' => 1, 'Nombre' => 'Área prueba', 'Descripcion' => 'Descripción original', 'Vigente' => 1]);
    $db->table('dbo.catcCampus')->insert(['IdCampus' => 1, 'Nombre' => 'Campus prueba', 'Descripcion' => 'Descripción original', 'Vigente' => 1]);
    $db->table('dbo.catcFuentes')->insert(['IdFuente' => 1, 'Vigente' => 1]);
    $db->table('dbo.catdActivos')->insert(['IdActivo' => 1, 'Vigente' => 1]);
    $db->table('dbo.catdActivoIdentificadorFuente')->insert(['IdActivoIdentificador' => 1, 'IdActivo' => 1, 'IdFuente' => 1, 'TipoIdentificador' => 'HOSTNAME',
        'ValorIdentificador' => 'equipo-prueba', 'FechaInicio' => '2026-01-01 00:00:00.000', 'FechaFin' => '2026-06-01 00:00:00.000', 'Vigente' => 0]);
    FakeDirectory::$instance->users = ['admina' => ['password' => 'CLAVE-FICTICIA', 'group' => true]];
    FakeBaseDatos::$instance->addUser('admina', 1, 'ADMINISTRADOR');
    $jar = new CookieJar;
    T::ok(login('admina', 'CLAVE-FICTICIA', $jar)->getStatusCode() === 200, 'sesión de prueba iniciada');

    return $jar;
}

function column(string $table, string $key, string $column): mixed
{
    return DB::connection('sqlsrv')->table($table)->where($key, 1)->value($column);
}

T::section('Catálogos de referencia (áreas)');
$jar = optionalWorld();
$r = T::http('PUT', '/api/v1/catalogos/areas/1', ['nombre' => 'Área renombrada'], $jar);
T::ok($r->getStatusCode() === 200 && column('dbo.catcAreas', 'IdArea', 'Descripcion') === 'Descripción original', 'descripción omitida → se conserva');
$r = T::http('PUT', '/api/v1/catalogos/areas/1', ['nombre' => 'Área renombrada', 'descripcion' => 'Nueva'], $jar);
T::ok($r->getStatusCode() === 200 && column('dbo.catcAreas', 'IdArea', 'Descripcion') === 'Nueva', 'descripción enviada → se actualiza');
$r = T::http('PUT', '/api/v1/catalogos/areas/1', ['nombre' => 'Área renombrada', 'descripcion' => ''], $jar);
T::ok($r->getStatusCode() === 200 && column('dbo.catcAreas', 'IdArea', 'Descripcion') === null, 'descripción "" → se borra (como envía el formulario)');
T::http('PUT', '/api/v1/catalogos/areas/1', ['nombre' => 'Área renombrada', 'descripcion' => 'Otra'], $jar);
$r = T::http('PUT', '/api/v1/catalogos/areas/1', ['nombre' => 'Área renombrada', 'descripcion' => null], $jar);
T::ok($r->getStatusCode() === 200 && column('dbo.catcAreas', 'IdArea', 'Descripcion') === null, 'descripción null → se borra');
$r = T::http('PUT', '/api/v1/catalogos/areas/1', ['descripcion' => 'x'], $jar);
T::ok($r->getStatusCode() === 422, 'un campo obligatorio omitido sigue siendo un error de validación');

T::section('Campus');
$jar = optionalWorld();
$r = T::http('PUT', '/api/v1/catalogos/campus/1', ['nombre' => 'Campus renombrado', 'vigente' => true], $jar);
T::ok($r->getStatusCode() === 200 && column('dbo.catcCampus', 'IdCampus', 'Descripcion') === 'Descripción original', 'descripción omitida → se conserva');
$r = T::http('PUT', '/api/v1/catalogos/campus/1', ['nombre' => 'Campus renombrado', 'descripcion' => null, 'vigente' => true], $jar);
T::ok($r->getStatusCode() === 200 && column('dbo.catcCampus', 'IdCampus', 'Descripcion') === null, 'descripción null → se borra');

T::section('Identificadores de activo: el intervalo cerrado no se reabre por omisión');
$jar = optionalWorld();
$base = ['activo_id' => 1, 'fuente_id' => 1, 'tipo' => 'HOSTNAME', 'valor' => 'equipo-prueba'];
$table = 'dbo.catdActivoIdentificadorFuente';
$r = T::http('PUT', '/api/v1/catalogos/identificadores-activo/1', $base, $jar);
T::ok($r->getStatusCode() === 200 && column($table, 'IdActivoIdentificador', 'FechaFin') === '2026-06-01 00:00:00.000'
    && (int) column($table, 'IdActivoIdentificador', 'Vigente') === 0, 'inicio y fin omitidos → se conservan (sigue cerrado)');
$r = T::http('PUT', '/api/v1/catalogos/identificadores-activo/1', $base + ['fin' => '2025-12-01T00:00:00Z'], $jar);
T::ok($r->getStatusCode() === 422 && column($table, 'IdActivoIdentificador', 'FechaFin') === '2026-06-01 00:00:00.000', 'fin anterior al inicio guardado → 422');
$r = T::http('PUT', '/api/v1/catalogos/identificadores-activo/1', $base + ['fin' => '2026-07-01T00:00:00Z'], $jar);
T::ok($r->getStatusCode() === 200 && column($table, 'IdActivoIdentificador', 'FechaFin') === '2026-07-01 00:00:00.000', 'fin enviado → se actualiza');
$r = T::http('PUT', '/api/v1/catalogos/identificadores-activo/1', $base + ['fin' => null], $jar);
T::ok($r->getStatusCode() === 200 && column($table, 'IdActivoIdentificador', 'FechaFin') === null
    && (int) column($table, 'IdActivoIdentificador', 'Vigente') === 1, 'fin null explícito → se reabre (intencional)');
