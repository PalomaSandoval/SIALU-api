<?php

// Instala los campos de responsable y dirección y actualiza los procedimientos de circuitos.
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
    foreach (['catdCircuitos', 'movdIncidenteCircuitoDetalle', 'catdProveedoresServicio', 'catdCircuitoNodoOrion'] as $table) {
        if (! $db->getSchemaBuilder()->hasTable($table)) throw new RuntimeException("Falta dbo.{$table}.");
    }
    $sql = file_get_contents(__DIR__.'/../database/migrations/051_responsable_direccion_circuitos.sql');
    if ($sql === false) throw new RuntimeException('No se pudo leer la migración 051.');
    $db->beginTransaction();
    try {
        foreach (preg_split('/^\s*GO\s*$/mi', $sql) as $batch) {
            if (trim($batch) !== '') $db->unprepared($batch);
        }
        foreach (['sp_MantenerCircuito', 'sp_ConsultarAdminCircuitosOrion', 'sp_AltaCircuitoOrion'] as $procedure) {
            if ($db->selectOne("SELECT OBJECT_ID('dbo.{$procedure}', 'P') AS id")->id === null) {
                throw new RuntimeException("No se creó dbo.{$procedure}.");
            }
        }
        if ($apply) {
            $db->commit();
            echo "Campos y procedimientos de circuitos instalados.\n";
        } else {
            $db->rollBack();
            echo "Migración 051 validada con ROLLBACK.\n";
        }
    } catch (Throwable $e) {
        if ($db->transactionLevel() > 0) $db->rollBack();
        throw $e;
    }
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage().PHP_EOL);
    exit(1);
}
