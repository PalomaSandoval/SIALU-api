<?php

// Migracion 047: tablas de correos de caida y recuperacion de circuitos.
//   php scripts/migrate-circuit-mail.php --check   (valida dentro de una transaccion con ROLLBACK)
//   php scripts/migrate-circuit-mail.php --apply   (confirma)
// Despues de --apply: scripts/windows-service/grant-scheduler-sql.sql (permisos del programador).

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if (! in_array('--check', $argv, true) && ! in_array('--apply', $argv, true)) {
    echo "Use --check para validar con ROLLBACK o --apply para confirmar.\n";
    exit(0);
}

try {
    App\Modulos\Integraciones\Ingesta\BaseDatosIngesta::verifyConfiguredConnection();
    $db = Illuminate\Support\Facades\DB::connection(App\Modulos\Integraciones\Ingesta\BaseDatosIngesta::name());
    $batches = preg_split('/^\s*GO\s*$/mi', file_get_contents(__DIR__.'/../database/migrations/047_correos_circuitos.sql'));
    $db->beginTransaction();
    try {
        foreach ($batches as $batch) {
            if (trim($batch) !== '') {
                $db->unprepared($batch);
            }
        }
        $tables = ['movdIncidenteCircuito', 'movdIncidenteCircuitoDetalle', 'movdCorreoSaliente', 'movdCorreoSalienteIntento', 'movdCorreoEntrante', 'movdCorreoBuzon'];
        foreach ($tables as $table) {
            if ($db->selectOne('SELECT OBJECT_ID(?, N\'U\') AS id', ['dbo.'.$table])->id === null) {
                throw new RuntimeException("No se creo dbo.{$table}.");
            }
        }
        if (in_array('--apply', $argv, true)) {
            $db->commit();
            echo "Migracion 047 aplicada.\n";
        } else {
            $db->rollBack();
            echo "Migracion 047 validada con ROLLBACK.\n";
        }
    } catch (Throwable $e) {
        if ($db->transactionLevel() > 0) {
            $db->rollBack();
        }
        throw $e;
    }
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage().PHP_EOL);
    exit(1);
}
