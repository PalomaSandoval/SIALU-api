<?php

/** Synchronize dbo.catdCircuitos.Switch from the Caption of each circuit's single active Orion NodeID. */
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
    $source = App\Services\Ingestion\SourceIdentity::id('orion');
    $names = app(App\Services\Catalogos\OrionSwitchNames::class);
    $circuits = $db->select('SELECT IdCircuito, CID, [Switch] AS NombreSwitch FROM dbo.catdCircuitos ORDER BY IdCircuito');
    $links = $db->select('SELECT IdCircuito, NodeID FROM dbo.catdCircuitoNodoOrion WHERE IdFuente=? AND Vigente=1', [$source]);
    $byCircuit = [];
    foreach ($links as $link) $byCircuit[(int) $link->IdCircuito][] = (int) $link->NodeID;

    $changes = [];
    $skipped = 0;
    foreach ($circuits as $circuit) {
        $id = (int) $circuit->IdCircuito;
        $nodes = $byCircuit[$id] ?? [];
        if (count($nodes) !== 1) {
            echo "OMITIDO CID {$circuit->CID}: ".(count($nodes) ? 'tiene varios NodeID activos' : 'no tiene NodeID activo').".\n";
            $skipped++;
            continue;
        }
        $name = $names->forNode($nodes[0]);
        if ($name === null || mb_strlen($name) > 150) {
            echo "OMITIDO CID {$circuit->CID}: Orion no devolvió un nombre válido para NodeID {$nodes[0]}.\n";
            $skipped++;
            continue;
        }
        if (trim((string) $circuit->NombreSwitch) === $name) continue;
        $changes[] = [$id, (string) $circuit->CID, (string) $circuit->NombreSwitch, $name];
        echo "CAMBIO CID {$circuit->CID}: {$circuit->NombreSwitch} → {$name}\n";
    }

    if ($apply && $changes) {
        $db->transaction(function () use ($db, $changes) {
            foreach ($changes as [$id, $cid, $old, $name]) {
                $affected = $db->update('UPDATE dbo.catdCircuitos SET [Switch]=? WHERE IdCircuito=? AND [Switch]=?', [$name, $id, $old]);
                if ($affected !== 1) throw new RuntimeException("El switch de CID {$cid} cambió durante la sincronización; se revirtieron los cambios.");
            }
        });
    }
    echo count($changes).($apply ? ' switch(es) actualizados' : ' switch(es) por actualizar').", {$skipped} omitido(s).\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage().PHP_EOL);
    exit(1);
}
