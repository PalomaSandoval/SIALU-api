<?php

namespace App\Modulos\CorreosCircuitos;

use App\Modulos\Integraciones\Ingesta\BaseDatosIngesta;
use App\Modulos\Integraciones\Ingesta\IdentidadFuente;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Crea incidentes y avisos pendientes a partir de lo que la ingesta de Orion ya dejó en movdDisponibilidad.
 * No escribe en movdDisponibilidad, movdEventos ni en los catálogos: solo los lee. Así un fallo aquí nunca afecta a la
 * ingesta, y solo cuentan los DOWN/UP que de verdad abrieron (IdEventoDown) o cerraron (IdEventoUp) un intervalo.
 *
 * Reglas de una caída avisable:
 *  - intervalo de nodo (TipoObjeto NODO) de la fuente Orion, sin mantenimiento;
 *  - el NodeID tiene hoy una asociación vigente con un circuito vigente de un proveedor vigente (y en la lista
 *    CIRCUIT_MAIL_PROVIDERS, si se indicó);
 *  - el evento DOWN se procesó en SIALU desde CIRCUIT_MAIL_START_AT y como máximo CIRCUIT_MAIL_MAX_EVENT_LAG_MINUTES
 *    después de ocurrir (las cargas históricas o recuperaciones de atraso no avisan).
 * La recuperación solo se avisa a quien recibió (o tiene en curso) el aviso de caída de ese mismo incidente.
 */
class DetectorIncidentes
{
    private ?bool $hasStoredHtml = null;

    public function __construct(
        private ConfiguracionCorreos $config,
        private CompositorMensajes $composer,
        private RenderizadorHtmlAvisos $htmlRenderer,
    ) {}

    /** @return array{incidents:int,caida:int,recuperacion:int,sin_destinatarios:int} */
    public function detect(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now('UTC');
        $db = $this->db();
        $source = IdentidadFuente::id('orion');
        $start = $this->config->startAt();
        $lag = $this->config->maxEventLagMinutes();
        $stats = ['incidents' => 0, 'caida' => 0, 'recuperacion' => 0, 'sin_destinatarios' => 0];

        // Cota del índice IX_movdDisponibilidad_Fecha: nada anterior a start - lag, ni a "ahora - lag - 1 día"
        // (un DOWN más viejo ya no puede cumplir la regla de atraso con un procesamiento futuro).
        $from = $start->subMinutes($lag)->max($now->subMinutes($lag)->subDay());
        $providers = $this->config->providers();
        $providerFilter = $providers === [] ? '' : ' AND p.Nombre IN ('.implode(',', array_fill(0, count($providers), '?')).')';
        $rows = $db->select(
            "SELECT d.IdDisponibilidad, d.IdFuente, d.IdEventoDown, d.FechaDown,
                    c.IdCircuito, c.CID, c.Enlace, c.[Switch] AS [Switch], c.CapacidadMbps,
                    c.NombreResponsable, c.Direccion, p.IdProveedor, p.Nombre AS Proveedor
               FROM dbo.movdDisponibilidad AS d
               JOIN dbo.movdEventos AS e ON e.IdEvento = d.IdEventoDown AND e.IdFuente = d.IdFuente
               JOIN dbo.catdCircuitoNodoOrion AS n ON n.IdFuente = d.IdFuente AND n.Vigente = 1
               JOIN dbo.catdCircuitos AS c ON c.IdCircuito = n.IdCircuito AND c.Vigente = 1
               JOIN dbo.catdProveedoresServicio AS p ON p.IdProveedor = c.IdProveedor AND p.Vigente = 1
              WHERE d.IdFuente = ? AND d.TipoObjeto = 'NODO' AND d.EnMantenimiento = 0
                AND d.FechaDown >= ?
                AND e.FechaProcesamiento >= ?
                AND DATEDIFF_BIG(second, d.FechaDown, e.FechaProcesamiento) <= ? -- sin cota inferior: un reloj de Orion adelantado no es carga histórica
                AND NOT EXISTS (SELECT 1 FROM dbo.movdIncidenteCircuito AS i
                                 WHERE i.IdDisponibilidad = d.IdDisponibilidad AND i.IdProveedor = p.IdProveedor){$providerFilter}
              ORDER BY d.IdDisponibilidad, p.IdProveedor, c.CID",
            array_merge([$source, $this->sql($from), $this->sql($start), $lag * 60], $providers)
        );
        $groups = [];
        foreach ($rows as $r) {
            $groups[$r->IdDisponibilidad.'|'.$r->IdProveedor][] = $r;
        }
        foreach ($groups as $group) {
            $created = $this->createDownIncident($db, $group);
            if ($created === null) {
                continue;
            }
            $stats['incidents']++;
            $stats['caida'] += $created;
            $stats['sin_destinatarios'] += $created === 0 ? 1 : 0;
        }

        // Recuperaciones: el intervalo del incidente ya tiene IdEventoUp (lo cerró un UP real).
        $closed = $db->select(
            "SELECT i.IdIncidente, d.FechaUp, d.IdEventoUp
               FROM dbo.movdIncidenteCircuito AS i
               JOIN dbo.movdDisponibilidad AS d ON d.IdDisponibilidad = i.IdDisponibilidad
               JOIN dbo.movdEventos AS e ON e.IdEvento = d.IdEventoUp AND e.IdFuente = d.IdFuente
              WHERE i.FechaUp IS NULL AND i.EsEnsayo = 0 AND d.FechaUp IS NOT NULL AND d.IdEventoUp IS NOT NULL
                AND e.FechaProcesamiento >= ?
              ORDER BY i.IdIncidente",
            [$this->sql($start)]
        );
        foreach ($closed as $c) {
            $stats['recuperacion'] += $this->closeIncident($db, (int) $c->IdIncidente, $this->sql(CarbonImmutable::parse($c->FechaUp, 'UTC')), (int) $c->IdEventoUp);
        }

        return $stats;
    }

    /** @return int|null Número de avisos creados; null si otro proceso ya creó el incidente. */
    private function createDownIncident(ConnectionInterface $db, array $group): ?int
    {
        $first = $group[0];
        try {
            return $db->transaction(function () use ($db, $group, $first) {
                $exists = $db->table('dbo.movdIncidenteCircuito')->lockForUpdate()
                    ->where('IdDisponibilidad', $first->IdDisponibilidad)->where('IdProveedor', $first->IdProveedor)->exists();
                if ($exists) {
                    return null;
                }
                $id = (int) $db->table('dbo.movdIncidenteCircuito')->insertGetId([
                    'IdFuente' => $first->IdFuente, 'IdDisponibilidad' => $first->IdDisponibilidad, 'IdEventoDown' => $first->IdEventoDown,
                   'IdProveedor' => $first->IdProveedor, 'Proveedor' => $first->Proveedor,
                    'FechaDown' => $this->sql(CarbonImmutable::parse($first->FechaDown, 'UTC')), 'EsEnsayo' => 0,
                ], 'IdIncidente');
                foreach ($group as $c) {
                    $this->insertDetail($db, $id, $c);
                }
                $incident = $this->incident($db, $id);
                $recipients = $this->config->recipients();
                $queued = 0;
                foreach ($recipients as $address) {
                    $ok = $this->insertOutbound($db, $incident, 'CAIDA', $address, null);
                    if ($ok) {
                        $queued++;
                    }
                }

                return $queued;
            });
        } catch (QueryException $e) {
            if ($this->isDuplicate($e)) {
                return null; // otro proceso ganó la carrera; las claves únicas protegen el resultado
            }
            throw $e;
        }
    }

    private function closeIncident(ConnectionInterface $db, int $incidentId, string $up, ?int $eventUp): int
    {
        return $db->transaction(function () use ($db, $incidentId, $up, $eventUp) {
            $updated = $db->update(
                'UPDATE dbo.movdIncidenteCircuito SET FechaUp = ?, IdEventoUp = ?, FechaRecuperacion = SYSUTCDATETIME()
                  WHERE IdIncidente = ? AND FechaUp IS NULL AND FechaDown <= ?',
                [$up, $eventUp, $incidentId, $up]
            );
            if ($updated !== 1) {
                return 0;
            }
            $incident = $this->incident($db, $incidentId);
            $count = 0;
            $downs = $db->table('dbo.movdCorreoSaliente')->where('IdIncidente', $incidentId)->where('Tipo', 'CAIDA')
                ->whereNull('IdContacto')->whereIn('Destinatario', $this->config->recipients())
                ->where('Estado', '<>', 'OMITIDO')->orderBy('IdCorreoSaliente')->get();
            foreach ($downs as $down) {
                $count += $this->insertOutbound($db, $incident, 'RECUPERACION',
                    (string) $down->Destinatario, $down) ? 1 : 0;
            }

            return $count;
        });
    }

    private function insertDetail(ConnectionInterface $db, int $incidentId, object $c): void
    {
        $db->table('dbo.movdIncidenteCircuitoDetalle')->insert([
            'IdIncidente' => $incidentId, 'IdCircuito' => $c->IdCircuito, 'CID' => $c->CID, 'Enlace' => $c->Enlace,
            'Switch' => $c->Switch, 'CapacidadMbps' => $c->CapacidadMbps,
            'NombreResponsable' => $c->NombreResponsable, 'Direccion' => $c->Direccion,
        ]);
    }

    /** Inserta un aviso si no existe ya para ese incidente/intervalo, tipo y destinatario. */
    private function insertOutbound(ConnectionInterface $db, array $incident, string $type, string $to, ?object $down): bool
    {
        $duplicate = $db->table('dbo.movdCorreoSaliente')->lockForUpdate()->where('Tipo', $type)->where('Destinatario', $to)
            ->where(function ($q) use ($incident) {
                $q->where('IdIncidente', $incident['id']);
                if ($incident['interval'] !== null) {
                    $q->orWhere('IdDisponibilidad', $incident['interval']);
                }
            })->exists();
        if ($duplicate) {
            return false;
        }
        $message = $this->composer->compose($incident, $type);
        $outbound = [
            'IdIncidente' => $incident['id'], 'IdDisponibilidad' => $incident['interval'], 'Tipo' => $type,
            'IdCorreoCaida' => $down?->IdCorreoSaliente, 'IdContacto' => null, 'Destinatario' => $to,
            'MessageId' => self::newMessageId($this->config->fromAddress()), 'InReplyTo' => $down?->MessageId,
            'Asunto' => $message['subject'], 'Cuerpo' => $message['body'],
            'Estado' => 'PENDIENTE',
        ];
        // La columna se despliega por separado; mientras no exista, el programador conserva el flujo anterior.
        $this->hasStoredHtml ??= $db->getSchemaBuilder()->hasColumn('movdCorreoSaliente', 'CuerpoHtml');
        if ($this->hasStoredHtml) {
            $outbound['CuerpoHtml'] = $this->htmlRenderer->render($incident, $type, $type === 'CAIDA' ? $incident['contacts'] : []);
        }
        $db->table('dbo.movdCorreoSaliente')->insert($outbound);

        return true;
    }

    /** Datos del incidente tal como los usa CompositorMensajes. */
    public function incident(ConnectionInterface $db, int $id): array
    {
        $i = $db->table('dbo.movdIncidenteCircuito')->where('IdIncidente', $id)->first();
        $circuits = $db->table('dbo.movdIncidenteCircuitoDetalle')->where('IdIncidente', $id)->orderBy('CID')->get();

        return [
            'id' => (int) $i->IdIncidente, 'interval' => $i->IdDisponibilidad === null ? null : (int) $i->IdDisponibilidad,
            'node_id' => (int) $i->NodeID, 'provider_id' => (int) $i->IdProveedor, 'provider' => (string) $i->Proveedor,
            'down' => (string) $i->FechaDown, 'up' => $i->FechaUp === null ? null : (string) $i->FechaUp,
            'circuits' => $circuits->map(fn ($c) => ['cid' => (string) $c->CID, 'enlace' => (string) $c->Enlace, 'switch' => (string) $c->Switch,
                'capacidad' => $c->CapacidadMbps === null ? null : (int) $c->CapacidadMbps,
                'nombre_responsable' => $c->NombreResponsable === null ? null : (string) $c->NombreResponsable,
                'direccion' => $c->Direccion === null ? null : (string) $c->Direccion])->all(),
            'contacts' => $this->htmlRenderer->contacts($db, (int) $i->IdProveedor),
        ];
    }

    public static function newMessageId(string $from): string
    {
        $domain = substr(strrchr($from, '@') ?: '@sialu.local', 1);

        return 'sialu.'.bin2hex(random_bytes(12)).'@'.$domain;
    }

    private function isDuplicate(QueryException $e): bool
    {
        return in_array((int) ($e->errorInfo[1] ?? 0), [2601, 2627], true);
    }

    private function sql(CarbonImmutable $t): string
    {
        return $t->utc()->format('Y-m-d H:i:s.v');
    }

    protected function db(): ConnectionInterface
    {
        return DB::connection(BaseDatosIngesta::name());
    }
}
