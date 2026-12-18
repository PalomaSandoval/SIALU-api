<?php

namespace App\Modulos\Monitoreo\Disponibilidad;

use App\Http\Controllers\Controller;
use App\Modulos\Integraciones\Orion\ClienteOrion;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Read only: NodeID and Caption of every node in Orion.Nodes, queried through SWIS to pick one node.
 *
 * A SWIS query may hold the request for up to two minutes (60 s per port, primary and fallback), and the API is served
 * one request at a time, so the list is cached: a successful answer for CACHE_SECONDS, a failure for
 * FAILURE_CACHE_SECONDS (later requests answer 503 at once instead of waiting for Orion again).
 */
class NodosOrionController extends Controller
{
    public const CACHE_KEY = 'sialu:orion-nodes:v1';

    private const CACHE_SECONDS = 300;

    private const FAILURE_CACHE_SECONDS = 60;

    public function index()
    {
        $cached = Cache::get(self::CACHE_KEY);
        if (is_array($cached) && array_key_exists('nodes', $cached)) {
            return $cached['nodes'] === null ? $this->unavailable() : response()->json(['data' => $cached['nodes']]);
        }

        try {
            $rows = $this->client()->query('SELECT n.NodeID, n.Caption FROM Orion.Nodes n ORDER BY n.Caption');
        } catch (Throwable $e) {
            Log::warning('No fue posible listar los nodos de Orion.', ['type' => class_basename($e)]);
            Cache::put(self::CACHE_KEY, ['nodes' => null], self::FAILURE_CACHE_SECONDS);

            return $this->unavailable();
        }

        $nodes = [];
        foreach ($rows as $row) {
            $id = is_array($row) ? filter_var($row['NodeID'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
            if ($id === false) {
                continue;
            }
            $caption = is_string($row['Caption'] ?? null) ? trim($row['Caption']) : '';
            $nodes[] = ['node_id' => $id, 'nombre' => $caption];
        }
        Cache::put(self::CACHE_KEY, ['nodes' => $nodes], self::CACHE_SECONDS);

        return response()->json(['data' => $nodes]);
    }

    private function unavailable()
    {
        return response()->json(['message' => 'No fue posible obtener la lista de nodos de Orion. Intente nuevamente en un minuto.'], 503);
    }

    /** Separate so tests can replace the SWIS client. */
    protected function client(): ClienteOrion
    {
        return new ClienteOrion;
    }
}
