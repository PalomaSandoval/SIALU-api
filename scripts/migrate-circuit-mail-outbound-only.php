<?php

// Migración 049: retira las tablas de correos entrantes ya vacías.
// php scripts/migrate-circuit-mail-outbound-only.php --check | --apply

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
    $db->beginTransaction();
    try {
        $db->unprepared(file_get_contents(__DIR__.'/../database/migrations/049_retirar_correo_entrante.sql'));
        foreach (['movdCorreoEntrante', 'movdCorreoBuzon'] as $table) {
            if ($db->selectOne('SELECT OBJECT_ID(?, N\'U\') AS id', ['dbo.'.$table])->id !== null) {
                throw new RuntimeException("No se retiró dbo.{$table}.");
            }
        }
        if (in_array('--apply', $argv, true)) {
            $db->commit();
            echo "Migración 049 aplicada.\n";
        } else {
            $db->rollBack();
            echo "Migración 049 validada con ROLLBACK.\n";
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
