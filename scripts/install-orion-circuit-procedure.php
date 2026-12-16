<?php

// Instala consulta y mantenimiento de circuitos Orion. --check usa ROLLBACK; --apply confirma.
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$apply = in_array('--apply', $argv, true);
if (! $apply && ! in_array('--check', $argv, true)) {
    echo "Sin cambios. Use --check o --apply.\n";
    exit(0);
}

try {
    App\Modulos\Integraciones\Ingesta\BaseDatosIngesta::verifyConfiguredConnection();
    $db = Illuminate\Support\Facades\DB::connection(App\Modulos\Integraciones\Ingesta\BaseDatosIngesta::name());
    foreach (['catdCircuitoNodoOrion', 'catdCircuitos', 'catdProveedoresServicio', 'catdContactosProveedor'] as $table) {
        if (! $db->getSchemaBuilder()->hasTable($table)) throw new RuntimeException("Falta dbo.{$table}.");
    }
    if (! $db->getSchemaBuilder()->hasColumn('catdContactosProveedor', 'NombreContacto')) {
        throw new RuntimeException('Falta dbo.catdContactosProveedor.NombreContacto.');
    }
    $sourceId = App\Modulos\Integraciones\Ingesta\IdentidadFuente::id('orion');
    $db->beginTransaction();
    try {
        $sql = file_get_contents(__DIR__.'/../database/migrations/022_procedimientos_circuitos_orion.sql');
        if ($sql === false) throw new RuntimeException('No se pudo leer el archivo SQL de circuitos.');
        foreach (preg_split('/^\s*GO\s*$/mi', $sql) as $batch) {
            if (trim($batch) !== '') $db->unprepared($batch);
        }
        $db->select('EXEC dbo.sp_ConsultarCircuitosOrion @IdFuente=?, @NodeIDs=?', [$sourceId, '[]']);
        // Ejercita bajas individuales con IDs inexistentes: ninguna fila real cambia, incluso con --apply.
        $missing = 2147483647;
        $providerId = $db->table('dbo.catdProveedoresServicio')->where('Vigente', 1)->value('IdProveedor');
        $circuitId = $db->table('dbo.catdCircuitos')->where('Vigente', 1)->value('IdCircuito');
        foreach (['sp_MantenerCircuito' => 'IdCircuito', 'sp_MantenerContactoProveedor' => 'IdContacto'] as $procedure => $key) {
            $result = $db->selectOne("EXEC dbo.{$procedure} @Accion=2, @{$key}=?", [$missing]);
            if ((int) $result->FilasAfectadas !== 0) throw new RuntimeException("{$procedure} afectó datos durante la validación.");
        }
        if ($providerId !== null && $circuitId !== null) {
            $checks = [
                ['sp_MantenerProveedorServicio', 'IdProveedor', ['Nombre' => 'SIALU-VALIDACION-PROC']],
                ['sp_MantenerCircuito', 'IdCircuito', ['IdProveedor' => (int) $providerId, 'Switch' => 'A', 'Enlace' => 'B', 'CapacidadMbps' => 1, 'CID' => 'SIALU-VALIDACION-PROC']],
                ['sp_MantenerContactoProveedor', 'IdContacto', ['IdProveedor' => (int) $providerId, 'Tipo' => 'TELEFONO', 'Valor' => '0', 'OrdenEscalamiento' => 1]],
            ];
            foreach ($checks as [$procedure, $key, $fields]) {
                $sql = "EXEC dbo.{$procedure} @Accion=3, @{$key}=?";
                $bindings = [$missing];
                foreach ($fields as $name => $value) {
                    $sql .= ", @{$name}=?";
                    $bindings[] = $value;
                }
                $result = $db->selectOne($sql, $bindings);
                if ((int) $result->FilasAfectadas !== 0) throw new RuntimeException("{$procedure} afectó datos durante la validación.");
            }
        }
        if ($apply) {
            $db->commit();
            echo "Procedimientos instalados en SIALU.\n";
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
