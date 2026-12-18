<?php

namespace App\Modulos\Integraciones\Cobertura;

use App\Http\Controllers\Controller;
use App\Modulos\Integraciones\Ingesta\BaseDatosIngesta;
use App\Modulos\Integraciones\Ingesta\IdentidadFuente;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;

/**
 * Source registration plus the freshness of each of its streams.
 * The last attempt and the last successful query are reported separately: a failed
 * attempt does not make the data current.
 */
class EstadoIntegracionController extends Controller
{
    public function show(string $adapter)
    {
        abort_unless(in_array($adapter, ['orion', 'paloalto'], true), 404);
        try {
            $id = IdentidadFuente::id($adapter);
        } catch (RuntimeException $e) {
            return response()->json(['data' => ['registro' => 'sin_configurar', 'ultimo_intento' => null, 'ultimo_exito' => null, 'flujos' => []]]);
        }

        try {
            $historyStart = InicioHistoria::get();
        } catch (InvalidArgumentException $e) {
            Log::error('No fue posible consultar el estado de la integración.', ['exception' => $e]);

            return response()->json(['message' => 'No fue posible consultar el estado de la integración.'], 500);
        }
        $db = DB::connection(BaseDatosIngesta::name());
        $source = $db->table('dbo.catcFuentes')->where('IdFuente', $id)->first(['Nombre', 'Vigente']);
        $process = $adapter === 'orion' ? 'orion-node-v1' : 'paloalto-v1';
        $attempts = $db->table('dbo.movdProcesamiento')->where('IdFuente', $id)->where('Proceso', $process)
            ->when($historyStart !== null, fn ($q) => $q->where('FechaInicio', '>=', VigenciaIngesta::format($historyStart)));
        $last = (clone $attempts)->orderByDesc('IdLote')->first(['Estado', 'FechaInicio', 'FechaFin']);
        $success = (clone $attempts)->where('Estado', 'COMPLETADO')->orderByDesc('IdLote')->first(['FechaFin']);
        $evidence = new EvidenciaFlujos($db, $historyStart);
        $now = CarbonImmutable::now('UTC');
        $streams = [];
        foreach (EvidenciaFlujos::streamsOf($adapter) as $stream) {
            $fresh = $evidence->freshness($stream, $id, $now);
            unset($fresh['_cursor']);
            $streams[] = $fresh;
        }

        return response()->json(['data' => [
            'registro' => ! $source ? 'no_registrada' : ($source->Vigente ? 'activa' : 'inactiva'),
            'nombre' => $source->Nombre ?? null,
            'ultimo_intento' => $last ? ['estado' => $last->Estado, 'inicio' => $last->FechaInicio, 'fin' => $last->FechaFin] : null,
            'ultimo_exito' => $success->FechaFin ?? null,
            'inicio_historial' => VigenciaIngesta::format($historyStart),
            'flujos' => $streams,
        ]]);
    }
}
