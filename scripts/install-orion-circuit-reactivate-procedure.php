<?php

// Instala dbo.sp_ReactivarCircuitoOrion (046). --check usa ROLLBACK; --apply confirma.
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
    foreach (['catdCircuitoNodoOrion', 'catdCircuitos', 'catdProveedoresServicio'] as $table) {
        if (! $db->getSchemaBuilder()->hasTable($table)) throw new RuntimeException("Falta dbo.{$table}.");
    }
    $db->beginTransaction();
    try {
        $sql = file_get_contents(__DIR__.'/../database/migrations/046_reactivar_circuito_orion.sql');
        if ($sql === false) throw new RuntimeException('No se pudo leer 046_reactivar_circuito_orion.sql.');
        foreach (preg_split('/^\s*GO\s*$/mi', $sql) as $batch) {
            if (trim($batch) !== '') $db->unprepared($batch);
        }
        if ($db->selectOne("SELECT OBJECT_ID('dbo.sp_ReactivarCircuitoOrion', 'P') AS id")->id === null) {
            throw new RuntimeException('No se creó dbo.sp_ReactivarCircuitoOrion.');
        }
        if ($apply) {
            $db->commit();
            echo "dbo.sp_ReactivarCircuitoOrion instalado en SIALU.\n";
        } else {
            $db->rollBack();
            echo "Procedimiento validado con ROLLBACK.\n";
        }
    } catch (Throwable $e) {
        if ($db->transactionLevel() > 0) $db->rollBack();
        throw $e;
    }
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage().PHP_EOL);
    exit(1);
}
