<?php

// Instala la lectura administrativa de circuitos Orion (024). --check usa ROLLBACK; --apply confirma.
// Solo crea o altera procedimientos de lectura; no modifica filas de las tablas de circuitos.
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$apply = in_array('--apply', $argv, true);
if (! $apply && ! in_array('--check', $argv, true)) {
    echo "Sin cambios. Use --check o --apply.\n";
    exit(0);
}

try {
    $db = Illuminate\Support\Facades\DB::connection('sqlsrv');
    foreach (['catdCircuitoNodoOrion', 'catdCircuitos', 'catdProveedoresServicio', 'catdContactosProveedor'] as $table) {
        if (! $db->getSchemaBuilder()->hasTable($table)) throw new RuntimeException("Falta dbo.{$table}.");
    }
    foreach (['sp_MantenerCircuito', 'sp_MantenerContactoProveedor'] as $procedure) {
        if ($db->selectOne('SELECT OBJECT_ID(?, ?) AS id', ['dbo.'.$procedure, 'P'])->id === null) {
            throw new RuntimeException("Falta dbo.{$procedure}; instale antes 022_procedimientos_circuitos_orion.sql con scripts/install-orion-circuit-procedure.php.");
        }
    }
    $sourceId = App\Modulos\Integraciones\Ingesta\IdentidadFuente::id('orion');
    $db->beginTransaction();
    try {
        $sql = file_get_contents(__DIR__.'/../database/migrations/024_administracion_circuitos_orion.sql');
        if ($sql === false) throw new RuntimeException('No se pudo leer 024_administracion_circuitos_orion.sql.');
        foreach (preg_split('/^\s*GO\s*$/mi', $sql) as $batch) {
            if (trim($batch) !== '') $db->unprepared($batch);
        }
        $counts = [
            'proveedores' => count($db->select('EXEC dbo.sp_ConsultarAdminProveedoresServicio')),
            'circuitos' => count($db->select('EXEC dbo.sp_ConsultarAdminCircuitosOrion')),
            'asociaciones' => count($db->select('EXEC dbo.sp_ConsultarAdminCircuitoNodosOrion @IdFuente=?', [$sourceId])),
            'contactos' => count($db->select('EXEC dbo.sp_ConsultarAdminContactosProveedor')),
        ];
        foreach ($counts as $name => $total) echo "{$name}: {$total}\n";
        if ($apply) {
            $db->commit();
            echo "Procedimientos de lectura administrativa instalados en SIALU.\n";
        } else {
            $db->rollBack();
            echo "Procedimientos validados con ROLLBACK.\n";
        }
    } catch (Throwable $e) {
        if ($db->transactionLevel() > 0) $db->rollBack();
        throw $e;
    }
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage().PHP_EOL);
    exit(1);
}
