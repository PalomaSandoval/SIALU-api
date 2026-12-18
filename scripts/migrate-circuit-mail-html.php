<?php

// Migracion 048: copia HTML del aviso. Los avisos anteriores conservan CuerpoHtml = NULL.
// php scripts/migrate-circuit-mail-html.php --check | --apply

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
        $db->unprepared(file_get_contents(__DIR__.'/../database/migrations/048_guardar_html_correos_circuitos.sql'));
        if (! $db->getSchemaBuilder()->hasColumn('movdCorreoSaliente', 'CuerpoHtml')) {
            throw new RuntimeException('No se creo dbo.movdCorreoSaliente.CuerpoHtml.');
        }
        if (in_array('--apply', $argv, true)) {
            $db->commit();
            echo "Migracion 048 aplicada.\n";
        } else {
            $db->rollBack();
            echo "Migracion 048 validada con ROLLBACK.\n";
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
