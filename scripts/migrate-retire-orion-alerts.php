<?php

declare(strict_types=1);

use App\Modulos\Integraciones\Ingesta\BaseDatosIngesta;
use App\Modulos\Integraciones\Ingesta\IdentidadFuente;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

const VERSION = 'retire-orion-alerts-v1';

try {
    $mode = in_array('--apply', $argv, true) ? 'apply' : (in_array('--check', $argv, true) ? 'check' : 'preview');
    if (in_array('--apply', $argv, true) && in_array('--check', $argv, true)) {
        throw new RuntimeException('Elija --check o --apply.');
    }
    BaseDatosIngesta::verifyConfiguredConnection();
    $db = DB::connection(BaseDatosIngesta::name());
    $applied = $db->table('dbo.SialuSchemaChanges')->where('Version', VERSION)->exists();
    if ($applied) {
        echo "Migración ya aplicada.\n";
        exit(0);
    }
    if (! $db->getSchemaBuilder()->hasTable('movdAlertasOrion')) {
        throw new RuntimeException('Falta dbo.movdAlertasOrion sin registro de migración.');
    }
    $sourceId = IdentidadFuente::id('orion');
    $rows = $db->select('SELECT * FROM dbo.movdAlertasOrion ORDER BY IdAlerta');
    $maps = $db->select("SELECT * FROM dbo.catdMapeoSeveridad WHERE IdFuente = ? AND ValorOrigen LIKE N'AlertSeverity:%' ORDER BY IdMapeoSeveridad", [$sourceId]);
    $foreignKeys = $db->select("SELECT name FROM sys.foreign_keys WHERE referenced_object_id = OBJECT_ID(N'dbo.movdAlertasOrion')");
    if ($foreignKeys) {
        throw new RuntimeException('Hay llaves externas entrantes: no se retira la tabla.');
    }
    echo 'Alertas: '.count($rows).'; equivalencias exclusivas: '.count($maps).".\n";
    if ($mode === 'preview') {
        echo "Use --check para validar con ROLLBACK o --apply para respaldar y retirar.\n";
        exit(0);
    }
    $backupPath = null;
    if ($mode === 'apply') {
        $backup = json_encode(['version' => VERSION, 'created_at_utc' => gmdate('c'), 'database' => $db->selectOne('SELECT DB_NAME() AS name')->name,
            'alerts' => $rows, 'severity_mappings' => $maps], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        $directory = storage_path('app/audit-backups');
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('No se pudo crear el directorio de respaldos.');
        }
        $backupPath = $directory.'/orion-alerts-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(4)).'.json';
        if (file_put_contents($backupPath, $backup, LOCK_EX) !== strlen($backup) ||
            ! hash_equals(hash('sha256', $backup), hash_file('sha256', $backupPath))) {
            throw new RuntimeException('El respaldo de alertas no se pudo verificar.');
        }
        echo "Respaldo verificado: {$backupPath}\n";
    }

    $db->beginTransaction();
    try {
        $db->statement("EXEC sys.sp_set_session_context @key=N'SialuOrionSourceId', @value=?", [$sourceId]);
        // Si hubo cambios mientras se hacía el respaldo, no se descarta una fila nueva.
        $lockedRows = $db->select('SELECT * FROM dbo.movdAlertasOrion WITH (TABLOCKX, HOLDLOCK) ORDER BY IdAlerta');
        $lockedMaps = $db->select("SELECT * FROM dbo.catdMapeoSeveridad WHERE IdFuente = ? AND ValorOrigen LIKE N'AlertSeverity:%' ORDER BY IdMapeoSeveridad", [$sourceId]);
        if (serialize($lockedRows) !== serialize($rows) || serialize($lockedMaps) !== serialize($maps)) {
            throw new RuntimeException('Los datos de alertas cambiaron durante el respaldo.');
        }
        $sql = file_get_contents(__DIR__.'/../database/migrations/050_retirar_alertas_orion.sql');
        if ($sql === false) {
            throw new RuntimeException('No se pudo leer la migración 050.');
        }
        $db->unprepared($sql);
        $db->table('dbo.SialuSchemaChanges')->insert(['Version' => VERSION]);
        if ($db->getSchemaBuilder()->hasTable('movdAlertasOrion')) {
            throw new RuntimeException('La tabla de alertas aún existe.');
        }
        if ($mode === 'check') {
            $db->rollBack();
            echo "Validación correcta; cambios revertidos.\n";
        } else {
            $db->commit();
            echo "Alertas retiradas; DOWN/UP conservado.\n";
        }
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage().PHP_EOL);
    exit(1);
}
