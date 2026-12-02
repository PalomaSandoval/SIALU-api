<?php

namespace App\Services\Availability\Monthly;

use App\Services\Ingestion\IngestionDatabase;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Storage of monthly calculations from Orion.ResponseTime (migration 021). A finished calculation is immutable (also
 * enforced by triggers): its nodes, day sums and summaries are written once while EN_PROCESO, then it is closed with
 * the SHA-256 of its canonical content. Reports and PDFs are rebuilt only from these rows.
 *
 * Which calculation backs the report of a month: the most recent COMPLETA covering the whole month; if there is none
 * yet, the most recent COMPLETA provisional one. Earlier calculations stay stored for audit.
 */
class MonthlyCalculationRepository
{
    /** A calculation EN_PROCESO without a heartbeat for this long is closed as FALLIDA. */
    public const STALE_MINUTES = 10;

    public const FINAL = ['COMPLETA', 'FALLIDA'];

    public function __construct(private ?ConnectionInterface $db = null)
    {
        $this->db ??= DB::connection(IngestionDatabase::name());
    }

    public function db(): ConnectionInterface
    {
        return $this->db;
    }

    /** @return array{id: int, creada: bool} the new request, or the one of $month already pending or in progress. */
    public function request(string $month, string $origin, ?int $userId): array
    {
        return $this->db->transaction(function () use ($month, $origin, $userId): array {
            $this->lock('SIALU:disp-mensual-v2:solicitud');
            $open = $this->openFor($month);
            if ($open !== null) {
                return ['id' => $open, 'creada' => false];
            }

            return ['id' => $this->insert($month, $origin, $userId, 'PENDIENTE'), 'creada' => true];
        });
    }

    /** Creates a calculation directly EN_PROCESO (console generation). */
    public function start(string $month, string $origin, ?int $userId = null): int
    {
        return $this->insert($month, $origin, $userId, 'EN_PROCESO');
    }

    private function insert(string $month, string $origin, ?int $userId, string $state): int
    {
        $now = self::now();

        return (int) $this->db->table('dbo.movdDispCalculo')->insertGetId([
            'Uuid' => (string) Str::uuid(), 'Mes' => MonthlyPeriod::assertMonth($month), 'Origen' => $origin, 'IdUsuarioSolicita' => $userId,
            'FechaSolicitud' => $now, 'Estado' => $state, 'VersionCalculo' => MonthlyReportBuilder::VERSION,
        ] + ($state === 'EN_PROCESO' ? ['FechaInicio' => $now, 'Latido' => $now] : []), 'IdCalculo');
    }

    public function openFor(string $month): ?int
    {
        $id = $this->db->table('dbo.movdDispCalculo')->where('Mes', $month)->whereIn('Estado', ['PENDIENTE', 'EN_PROCESO'])->orderBy('IdCalculo')->value('IdCalculo');

        return $id === null ? null : (int) $id;
    }

    public function hasOpen(): bool
    {
        return $this->db->table('dbo.movdDispCalculo')->whereIn('Estado', ['PENDIENTE', 'EN_PROCESO'])->exists();
    }

    public function lastManualRequest(string $month): ?CarbonImmutable
    {
        $at = $this->db->table('dbo.movdDispCalculo')->where('Mes', $month)->where('Origen', 'MANUAL')->max('FechaSolicitud');

        return $at === null ? null : CarbonImmutable::parse($at, 'UTC');
    }

    /** Scheduled and manual calculations of $month requested in [$from, $to). */
    public function requestedBetween(string $month, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->db->table('dbo.movdDispCalculo')->where('Mes', $month)
            ->where('FechaSolicitud', '>=', $from->format('Y-m-d H:i:s.v'))->where('FechaSolicitud', '<', $to->format('Y-m-d H:i:s.v'))
            ->orderBy('IdCalculo')->get()->all();
    }

    /** The last finished calculation of $month, if any. */
    public function lastFinished(string $month): ?object
    {
        return $this->db->table('dbo.movdDispCalculo')->where('Mes', $month)->whereIn('Estado', self::FINAL)->orderByDesc('IdCalculo')->first();
    }

    /** Closes calculations whose process died. @return int closed */
    public function failStale(): int
    {
        $limit = CarbonImmutable::now('UTC')->subMinutes(self::STALE_MINUTES)->format('Y-m-d H:i:s.v');

        return $this->db->table('dbo.movdDispCalculo')->where('Estado', 'EN_PROCESO')
            ->where(fn ($q) => $q->where('Latido', '<', $limit)->orWhereNull('Latido'))
            ->update(['Estado' => 'FALLIDA', 'FechaFin' => self::now(), 'MensajeError' => 'El proceso dejó de responder; cálculo abandonado.']);
    }

    /** Takes the oldest pending request; null when there is none. */
    public function claim(): ?int
    {
        return $this->db->transaction(function (): ?int {
            $row = $this->db->selectOne("SELECT TOP 1 IdCalculo FROM dbo.movdDispCalculo WITH (UPDLOCK, READPAST, ROWLOCK)
                WHERE Estado = 'PENDIENTE' ORDER BY IdCalculo");
            if ($row === null) {
                return null;
            }
            $now = self::now();
            $updated = $this->db->table('dbo.movdDispCalculo')->where('IdCalculo', $row->IdCalculo)->where('Estado', 'PENDIENTE')
                ->update(['Estado' => 'EN_PROCESO', 'FechaInicio' => $now, 'Latido' => $now]);

            return $updated === 1 ? (int) $row->IdCalculo : null;
        });
    }

    public function heartbeat(int $id): void
    {
        $this->db->table('dbo.movdDispCalculo')->where('IdCalculo', $id)->where('Estado', 'EN_PROCESO')->update(['Latido' => self::now()]);
    }

    public function fail(int $id, string $message): void
    {
        $this->db->table('dbo.movdDispCalculo')->where('IdCalculo', $id)->where('Estado', 'EN_PROCESO')
            ->update(['Estado' => 'FALLIDA', 'FechaFin' => self::now(), 'MensajeError' => mb_substr($message, 0, 500)]);
    }

    /**
     * Writes the whole calculation and closes it in one transaction. The summaries are computed here, stored, read
     * back and recomputed from the stored node/day sums; any difference aborts the calculation.
     *
     * @param  array  $data  see MonthlyCalculationRunner::collect()
     * @return array{estado: string, hash: string, provisional: bool}
     */
    public function finish(int $id, array $data): array
    {
        $inventory = array_map(fn ($n, $nid) => ['node_id' => $nid] + $n, $data['nodos'], array_keys($data['nodos']));
        $labels = MonthlyReportBuilder::labels($inventory);
        $nodes = array_map(fn ($n) => ['node_id' => $n['node_id'], 'nombre' => self::text($n['nombre']),
            'area' => $labels[$n['node_id']]['area'], 'grupo' => $labels[$n['node_id']]['grupo']], $inventory);
        $days = MonthlyPeriod::daysInMonth($data['mes']);
        $report = MonthlyReportBuilder::build($nodes, $data['dias'], $days);

        return $this->db->transaction(function () use ($id, $data, $inventory, $labels, $report, $days): array {
            $this->lock('SIALU:disp-mensual-v2:cierre');
            $row = $this->db->table('dbo.movdDispCalculo')->where('IdCalculo', $id)->lockForUpdate()->first();
            if (! $row || $row->Estado !== 'EN_PROCESO') {
                throw new RuntimeException('El cálculo '.$id.' ya no está en proceso.');
            }
            if ($row->Mes !== $data['mes']) {
                throw new RuntimeException("El cálculo $id es de {$row->Mes}, no de {$data['mes']}.");
            }
            $byId = array_column($report['nodos'], null, 'node_id');
            $nodeRows = [];
            foreach ($inventory as $n) {
                $r = $byId[$n['node_id']];
                $nodeRows[] = [
                    'IdCalculo' => $id, 'NodoOrigen' => $n['node_id'], 'Nombre' => self::text($n['nombre']),
                    'Departamento' => $n['departamento'], 'Ciudad' => $n['ciudad'],
                    'Area' => $labels[$n['node_id']]['area'], 'Grupo' => $labels[$n['node_id']]['grupo'],
                    'Registros' => $r['registros'], 'SumaPonderada' => $r['suma'], 'Segundos' => $r['segundos'], 'Disponibilidad' => $r['disponibilidad'],
                ];
            }
            foreach (array_chunk($nodeRows, 100) as $chunk) {
                $this->db->table('dbo.movdDispCalculoNodo')->insert($chunk);
            }
            $dayRows = array_map(fn ($d) => ['IdCalculo' => $id, 'NodoOrigen' => $d['node_id'], 'Dia' => $d['dia'], 'Registros' => $d['registros'],
                'SumaPonderada' => $d['suma'], 'Segundos' => $d['segundos'], 'Caida' => MonthlyReportBuilder::drop($d['suma'], $d['segundos'])], $data['dias']);
            foreach (array_chunk($dayRows, 250) as $chunk) {
                $this->db->table('dbo.movdDispCalculoDia')->insert($chunk);
            }
            $summary = array_map(fn ($s) => [
                'IdCalculo' => $id, 'Orden' => $s['orden'], 'Nivel' => $s['nivel'], 'Area' => $s['area'], 'Grupo' => $s['grupo'],
                'TotalNodos' => $s['total_nodos'], 'NodosConDatos' => $s['con_datos'], 'SumaPonderada' => $s['suma'], 'Segundos' => $s['segundos'],
                'Disponibilidad' => $s['disponibilidad'], 'CaidaPorDia' => json_encode($s['caida_por_dia'], JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT),
            ], $report['resumen']);
            foreach (array_chunk($summary, 100) as $chunk) {
                $this->db->table('dbo.movdDispCalculoResumen')->insert($chunk);
            }

            $withData = count(array_filter($report['nodos'], fn ($n) => $n['registros'] > 0));
            $this->db->table('dbo.movdDispCalculo')->where('IdCalculo', $id)->update([
                'Provisional' => $data['provisional'], 'LocalInicio' => $data['local_inicio'], 'LocalFin' => $data['local_fin'],
                'UtcInicio' => $data['utc_inicio'], 'UtcFin' => $data['utc_fin'], 'UtcCorte' => $data['utc_corte'], 'LocalCorte' => $data['local_corte'],
                'RelojOrionUtc' => $data['reloj']['utc'], 'RelojOrionLocal' => $data['reloj']['local'],
                'TotalNodos' => count($inventory), 'NodosConDatos' => $withData, 'NodosSinDatos' => count($inventory) - $withData,
                'Registros' => $data['registros'],
                'Advertencias' => $data['advertencias'] === [] ? null : json_encode($data['advertencias'], JSON_UNESCAPED_UNICODE),
            ]);

            // What was stored must rebuild exactly the same report.
            $stored = $this->stored($id);
            $rebuilt = MonthlyReportBuilder::build(array_map(fn ($n) => array_intersect_key($n, array_flip(['node_id', 'nombre', 'area', 'grupo'])), $stored['nodos']),
                $stored['dias_crudos'], $days);
            if (self::comparable($rebuilt['resumen']) !== self::comparable($stored['resumen'])
                || self::comparable($rebuilt['nodos']) !== self::comparable($stored['nodos'])) {
                throw new RuntimeException('Lo guardado no reproduce el cálculo; se descarta.');
            }

            $hash = hash('sha256', $this->canonical($id));
            $this->db->table('dbo.movdDispCalculo')->where('IdCalculo', $id)->update([
                'Estado' => 'COMPLETA', 'HashContenido' => $hash, 'FechaFin' => self::now(), 'Latido' => self::now(),
            ]);

            return ['estado' => 'COMPLETA', 'hash' => $hash, 'provisional' => (bool) $data['provisional']];
        });
    }

    public function find(int $id): ?object
    {
        return $this->db->table('dbo.movdDispCalculo')->where('IdCalculo', $id)->first();
    }

    /** The calculation behind the report of $month (see class comment), or null. */
    public function current(string $month): ?object
    {
        return $this->db->table('dbo.movdDispCalculo')->where('Mes', $month)->where('Estado', 'COMPLETA')
            ->orderBy('Provisional')->orderByDesc('IdCalculo')->first();
    }

    /** @return array<string, object> current calculation by month, for the months listed */
    public function currentByMonth(array $months): array
    {
        $out = [];
        foreach ($this->db->table('dbo.movdDispCalculo')->whereIn('Mes', $months)->where('Estado', 'COMPLETA')
            ->orderBy('Provisional')->orderByDesc('IdCalculo')->get(['IdCalculo', 'Mes', 'Provisional', 'UtcCorte']) as $row) {
            $out[$row->Mes] ??= $row;
        }

        return $out;
    }

    /** Calculations of $month, newest first. */
    public function forMonth(string $month): array
    {
        return $this->db->table('dbo.movdDispCalculo')->where('Mes', $month)->orderByDesc('IdCalculo')->get()->all();
    }

    /** UTC offset (minutes) reported by Orion's clock at the latest calculation; null when none has it. */
    public function orionOffsetMinutes(): ?int
    {
        $row = $this->db->table('dbo.movdDispCalculo')->whereNotNull('RelojOrionUtc')->orderByDesc('IdCalculo')->first(['RelojOrionUtc', 'RelojOrionLocal']);
        if ($row === null) {
            return null;
        }
        $seconds = CarbonImmutable::parse($row->RelojOrionLocal, 'UTC')->getTimestamp() - CarbonImmutable::parse($row->RelojOrionUtc, 'UTC')->getTimestamp();

        return (int) round($seconds / 900) * 15;
    }

    /**
     * Report rows of one calculation exactly as stored.
     *
     * @return array{nodos: list<array>, resumen: list<array>, dias_crudos: list<array>}
     */
    public function stored(int $id): array
    {
        $calculation = $this->find($id);
        $days = MonthlyPeriod::daysInMonth($calculation->Mes);
        $raw = [];
        $cells = [];
        foreach ($this->db->table('dbo.movdDispCalculoDia')->where('IdCalculo', $id)->orderBy('NodoOrigen')->orderBy('Dia')->get() as $d) {
            $raw[] = ['node_id' => (int) $d->NodoOrigen, 'dia' => (int) $d->Dia, 'registros' => (int) $d->Registros,
                'suma' => MonthlyReportBuilder::dec($d->SumaPonderada), 'segundos' => MonthlyReportBuilder::dec($d->Segundos)];
            $cells[(int) $d->NodoOrigen][(int) $d->Dia] = MonthlyReportBuilder::fixed3($d->Caida);
        }
        $nodes = $this->db->table('dbo.movdDispCalculoNodo')->where('IdCalculo', $id)->get()
            ->map(function ($n) use ($cells, $days) {
                $row = ['node_id' => (int) $n->NodoOrigen, 'nombre' => $n->Nombre, 'area' => $n->Area, 'grupo' => $n->Grupo,
                    'estado' => (int) $n->Registros > 0 ? 'CON_DATOS' : 'SIN_DATOS', 'registros' => (int) $n->Registros,
                    'suma' => $n->SumaPonderada === null ? null : MonthlyReportBuilder::dec($n->SumaPonderada),
                    'segundos' => $n->Segundos === null ? null : MonthlyReportBuilder::dec($n->Segundos),
                    'disponibilidad' => MonthlyReportBuilder::fixed3($n->Disponibilidad), 'caida_por_dia' => []];
                for ($day = 1; $day <= $days; $day++) {
                    $row['caida_por_dia'][$day] = $cells[$row['node_id']][$day] ?? null;
                }

                return $row;
            })->all();
        usort($nodes, fn ($a, $b) => MonthlyReportBuilder::compare($a, $b));
        $summary = $this->db->table('dbo.movdDispCalculoResumen')->where('IdCalculo', $id)->orderBy('Orden')->get()
            ->map(fn ($r) => ['nivel' => $r->Nivel, 'area' => $r->Area, 'grupo' => $r->Grupo,
                'total_nodos' => (int) $r->TotalNodos, 'con_datos' => (int) $r->NodosConDatos, 'sin_datos' => (int) $r->TotalNodos - (int) $r->NodosConDatos,
                'suma' => $r->SumaPonderada === null ? null : MonthlyReportBuilder::dec($r->SumaPonderada),
                'segundos' => $r->Segundos === null ? null : MonthlyReportBuilder::dec($r->Segundos),
                'disponibilidad' => MonthlyReportBuilder::fixed3($r->Disponibilidad),
                'caida_por_dia' => self::dayMap(json_decode($r->CaidaPorDia, true, 4, JSON_THROW_ON_ERROR), $days),
                'orden' => (int) $r->Orden])->all();

        return ['nodos' => $nodes, 'resumen' => $summary, 'dias_crudos' => $raw];
    }

    /** Canonical text of everything a report shows, in a fixed order and format; its SHA-256 is HashContenido. */
    public function canonical(int $id): string
    {
        $c = $this->find($id);
        $time = fn ($v) => $v === null ? null : CarbonImmutable::parse($v, 'UTC')->format('Y-m-d H:i:s.v');
        $stored = $this->stored($id);
        $out = [
            'calculo' => $id, 'version' => $c->VersionCalculo, 'mes' => $c->Mes, 'provisional' => $c->Provisional === null ? null : (bool) $c->Provisional,
            'periodo' => [$time($c->LocalInicio), $time($c->LocalFin), $time($c->UtcInicio), $time($c->UtcFin), $time($c->UtcCorte), $time($c->LocalCorte)],
            'reloj' => [$time($c->RelojOrionUtc), $time($c->RelojOrionLocal)],
            'conteos' => [(int) $c->TotalNodos, (int) $c->NodosConDatos, (int) $c->NodosSinDatos, (int) $c->Registros],
            'nodos' => $this->db->table('dbo.movdDispCalculoNodo')->where('IdCalculo', $id)->orderBy('NodoOrigen')->get()
                ->map(fn ($n) => [(int) $n->NodoOrigen, $n->Nombre, $n->Departamento, $n->Ciudad, $n->Area, $n->Grupo, (int) $n->Registros,
                    $n->SumaPonderada === null ? null : MonthlyReportBuilder::dec($n->SumaPonderada),
                    $n->Segundos === null ? null : MonthlyReportBuilder::dec($n->Segundos), MonthlyReportBuilder::fixed3($n->Disponibilidad)])->all(),
            'dias' => $this->db->table('dbo.movdDispCalculoDia')->where('IdCalculo', $id)->orderBy('NodoOrigen')->orderBy('Dia')->get()
                ->map(fn ($d) => [(int) $d->NodoOrigen, (int) $d->Dia, (int) $d->Registros, MonthlyReportBuilder::dec($d->SumaPonderada),
                    MonthlyReportBuilder::dec($d->Segundos), MonthlyReportBuilder::fixed3($d->Caida)])->all(),
            'resumen' => array_map(fn ($s) => array_values($s), $stored['resumen']),
        ];

        return json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    public function verify(int $id): bool
    {
        $hash = $this->find($id)?->HashContenido;

        return $hash !== null && hash_equals($hash, hash('sha256', $this->canonical($id)));
    }

    /** Legacy captures of migration 020 («Availability Statistics»), kept unchanged for audit. */
    public function legacyCaptures(string $month): array
    {
        if (! $this->db->getSchemaBuilder()->hasTable('movdDispCaptura')) {
            return [];
        }

        return $this->db->table('dbo.movdDispCaptura')->where(fn ($q) => $q->where('MesAnterior', $month)->orWhere('MesActual', $month))
            ->orderByDesc('IdCaptura')->get(['IdCaptura', 'Origen', 'Estado', 'Valida', 'MesAnterior', 'MesActual', 'FechaInicio', 'FechaFin', 'VersionCalculo', 'HashContenido'])
            ->map(fn ($c) => ['id' => (int) $c->IdCaptura, 'origen' => $c->Origen, 'estado' => $c->Estado, 'valida' => (bool) $c->Valida,
                'periodo_orion' => $c->MesAnterior === $month ? 'Last Month' : 'This Month', 'inicio' => self::iso($c->FechaInicio),
                'fin' => self::iso($c->FechaFin), 'version' => $c->VersionCalculo, 'hash' => $c->HashContenido])->all();
    }

    private static function dayMap(array $json, int $days): array
    {
        $out = [];
        for ($day = 1; $day <= $days; $day++) {
            $out[$day] = MonthlyReportBuilder::fixed3($json[(string) $day] ?? null);
        }

        return $out;
    }

    private static function comparable(array $rows): array
    {
        return array_map(function ($r) {
            unset($r['nombre']);
            ksort($r);

            return $r;
        }, $rows);
    }

    private function lock(string $resource): void
    {
        $lock = $this->db->selectOne("DECLARE @r int; EXEC @r=sys.sp_getapplock @Resource=?, @LockMode='Exclusive', @LockOwner='Transaction', @LockTimeout=10000; SELECT @r AS result", [$resource]);
        if ((int) $lock->result < 0) {
            throw new RuntimeException('No se obtuvo el bloqueo '.$resource.'.');
        }
    }

    private static function text(?string $value): ?string
    {
        $value = $value === null ? '' : trim($value);

        return $value === '' ? null : $value;
    }

    public static function now(): string
    {
        return CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.v');
    }

    public static function iso(?string $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse($value, 'UTC')->toIso8601ZuluString('millisecond');
    }
}
