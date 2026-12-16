<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if (! in_array('--check', $argv, true) && ! in_array('--apply', $argv, true)) {
    echo "Use --check para validar con ROLLBACK o --apply para confirmar.\n";
    exit(0);
}

try {
    App\Modulos\Integraciones\Ingesta\BaseDatosIngesta::verifyConfiguredConnection();
    $db = Illuminate\Support\Facades\DB::connection('sqlsrv');
    $db->getPdo()->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, 180);
    $batches = preg_split('/^\s*GO\s*$/mi', file_get_contents(__DIR__.'/../database/migrations/039_metadatos_activos_y_retiro_columnas.sql'));
    $db->beginTransaction();
    try {
        foreach ($batches as $batch) {
            if (trim($batch) !== '') {
                $db->unprepared($batch);
            }
        }
        if (in_array('--apply', $argv, true)) {
            $db->commit();
            echo "Migracion 039 aplicada.\n";
        } else {
            $db->rollBack();
            echo "Migracion 039 validada con ROLLBACK.\n";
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
