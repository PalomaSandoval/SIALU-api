<?php

namespace App\Modulos\Monitoreo\Disponibilidad\ReporteMensual;

use App\Modulos\Integraciones\Orion\ClienteOrion;
use Carbon\CarbonImmutable;
use Closure;
use RuntimeException;
use Throwable;

/**
 * Computes one month of the report from Orion.ResponseTime through SWIS, read only:
 * 1. Orion's clock, and the month limits: local midnight of day 1 of the month and of the next month (Orion's own
 *    time zone), converted to UTC by Orion (TOUTC) to filter ObservationTimestamp. A closed month uses the whole
 *    calendar month; the current month is provisional up to Orion's clock at the time of the query.
 * 2. Orion.Nodes (inventory and classification).
 * 3. Per node and Orion local day: SUM(Availability × Weight), SUM(Weight) and the number of records, grouped by
 *    DATETRUNC('day', TOLOCAL(ObservationTimestamp)).
 * 4. Per node over the whole period: the same sums, as a check that the day rows cover exactly the same records
 *    (retried once, since in the provisional month Orion may still be writing records before the cut).
 * Nothing is guessed: any failure fails the calculation.
 */
class EjecutorCalculoMensual
{
    private const NODES_SQL = 'SELECT n.NodeID, n.Caption, n.CustomProperties.Department AS Department, '
        .'n.CustomProperties.City AS City FROM Orion.Nodes n ORDER BY n.NodeID';

    private const CLOCK_SQL = 'SELECT TOP 1 GETUTCDATE() AS Utc, GETDATE() AS Local FROM Orion.Nodes';

    public function __construct(private CalculoMensualRepository $repository, private ?Closure $swis = null)
    {
        $this->swis ??= fn (string $sql) => app(ClienteOrion::class)->query($sql);
    }

    /** Runs a claimed calculation to its end. @return array result of CalculoMensualRepository::finish() */
    public function run(int $id): array
    {
        $calculation = $this->repository->find($id) ?? throw new RuntimeException("El cálculo $id no existe.");
        try {
            $data = $this->collect((string) $calculation->Mes);
            $this->repository->heartbeat($id);

            return $this->repository->finish($id, $data);
        } catch (Throwable $e) {
            $this->repository->fail($id, self::message($e));
            throw $e;
        }
    }

    /** @return array calculation data for CalculoMensualRepository::finish() */
    public function collect(string $month): array
    {
        PeriodoMensual::assertMonth($month);
        $clock = $this->clock();
        $localStart = $month.'-01 00:00:00';
        $localEnd = PeriodoMensual::nextMonth($month).'-01 00:00:00';
        $limits = ($this->swis)("SELECT TOP 1 TOUTC('".str_replace(' ', 'T', $localStart)."') AS Inicio, "
            ."TOUTC('".str_replace(' ', 'T', $localEnd)."') AS Fin FROM Orion.Nodes")[0] ?? null;
        if (! isset($limits['Inicio'], $limits['Fin'])) {
            throw new RuntimeException('Orion no convirtió los límites del mes a UTC.');
        }
        $utcStart = CarbonImmutable::parse($limits['Inicio'], 'UTC');
        $utcEnd = CarbonImmutable::parse($limits['Fin'], 'UTC');
        $clockUtc = CarbonImmutable::parse($clock['utc'], 'UTC');
        if ($utcEnd->lte($utcStart)) {
            throw new RuntimeException('Límites del mes no válidos.');
        }
        if ($clockUtc->lte($utcStart)) {
            throw new RuntimeException("El mes $month todavía no comienza en Orion.");
        }
        $provisional = $clockUtc->lt($utcEnd);
        $cut = $provisional ? $clockUtc : $utcEnd;
        $localCut = $provisional ? $clock['local'] : $localEnd.'.000';

        $inventory = $this->inventory();
        $warnings = [];
        $attempt = 0;
        while (true) {
            $days = ($this->swis)(self::daysQuery($utcStart, $cut));
            $totals = ($this->swis)(self::totalsQuery($utcStart, $cut));
            $problems = self::compareTotals($days, $totals);
            if ($problems === []) {
                break;
            }
            if (++$attempt >= 2) {
                throw new RuntimeException('Las sumas diarias no corresponden a las del periodo: '.implode(' ', array_slice($problems, 0, 3)));
            }
        }

        $rows = [];
        $outside = [];
        $records = 0;
        foreach ($days as $row) {
            $nodeId = (int) $row['NodeID'];
            if (! isset($inventory[$nodeId])) {
                $outside[$nodeId] = true;

                continue;
            }
            $day = CarbonImmutable::parse($row['Dia'], 'UTC');
            if ($day->format('H:i:s') !== '00:00:00' || $day->format('Y-m') !== $month) {
                throw new RuntimeException("Orion devolvió el día local {$row['Dia']} fuera de $month.");
            }
            $rows[] = ['node_id' => $nodeId, 'dia' => (int) $day->format('j'), 'registros' => (int) $row['Registros'],
                'suma' => ConstructorReporteMensual::dec($row['SumaPonderada']), 'segundos' => ConstructorReporteMensual::dec($row['Segundos'])];
            $records += (int) $row['Registros'];
        }
        if ($outside !== []) {
            ksort($outside);
            $warnings[] = 'Orion.ResponseTime tiene registros de NodeID que ya no están en Orion.Nodes y no se incluyen: '.implode(', ', array_keys($outside)).'.';
        }

        return [
            'mes' => $month, 'reloj' => $clock, 'provisional' => $provisional,
            'local_inicio' => $localStart, 'local_fin' => $localEnd,
            'utc_inicio' => $utcStart->format('Y-m-d H:i:s.v'), 'utc_fin' => $utcEnd->format('Y-m-d H:i:s.v'),
            'utc_corte' => $cut->format('Y-m-d H:i:s.v'), 'local_corte' => CarbonImmutable::parse($localCut, 'UTC')->format('Y-m-d H:i:s.v'),
            'nodos' => $inventory, 'dias' => $rows, 'registros' => $records, 'advertencias' => $warnings,
        ];
    }

    /** Sums per node and Orion local day for [since, until), both UTC. */
    public static function daysQuery(CarbonImmutable $since, CarbonImmutable $until): string
    {
        $day = "DATETRUNC('day', TOLOCAL(rt.ObservationTimestamp))";

        return "SELECT rt.NodeID, $day AS Dia, SUM(rt.Availability * rt.Weight) AS SumaPonderada, SUM(rt.Weight) AS Segundos, "
            .'COUNT(rt.NodeID) AS Registros FROM Orion.ResponseTime AS rt '.self::where($since, $until)
            ." GROUP BY rt.NodeID, $day ORDER BY rt.NodeID, $day";
    }

    /** The same records per node over the whole period. */
    public static function totalsQuery(CarbonImmutable $since, CarbonImmutable $until): string
    {
        return 'SELECT rt.NodeID, SUM(rt.Availability * rt.Weight) AS SumaPonderada, SUM(rt.Weight) AS Segundos, '
            .'COUNT(rt.NodeID) AS Registros FROM Orion.ResponseTime AS rt '.self::where($since, $until).' GROUP BY rt.NodeID';
    }

    /**
     * Rows without Availability or without a positive Weight carry no evidence and would distort SUM(Weight).
     * Dates come from CarbonImmutable, never from raw input, so they are safe to embed in SWQL.
     */
    private static function where(CarbonImmutable $since, CarbonImmutable $until): string
    {
        return "WHERE rt.ObservationTimestamp >= '".$since->utc()->format('Y-m-d\TH:i:s.v')."' "
            ."AND rt.ObservationTimestamp < '".$until->utc()->format('Y-m-d\TH:i:s.v')."' "
            .'AND rt.Availability IS NOT NULL AND rt.Weight > 0';
    }

    /** @return list<string> differences between the day rows added up and the period totals, per node */
    public static function compareTotals(array $days, array $totals): array
    {
        $sum = [];
        foreach ($days as $row) {
            $id = (int) $row['NodeID'];
            $sum[$id] ??= ['suma' => '0', 'segundos' => '0', 'registros' => 0];
            $sum[$id]['suma'] = bcadd($sum[$id]['suma'], ConstructorReporteMensual::dec($row['SumaPonderada']), ConstructorReporteMensual::SUM_SCALE);
            $sum[$id]['segundos'] = bcadd($sum[$id]['segundos'], ConstructorReporteMensual::dec($row['Segundos']), ConstructorReporteMensual::SUM_SCALE);
            $sum[$id]['registros'] += (int) $row['Registros'];
        }
        $problems = [];
        $seen = [];
        foreach ($totals as $row) {
            $id = (int) $row['NodeID'];
            $seen[$id] = true;
            $mine = $sum[$id] ?? null;
            // Orion adds doubles; compare the weighted sums with a relative tolerance, seconds and records exactly.
            $suma = ConstructorReporteMensual::dec($row['SumaPonderada']);
            $tolerance = bcmul(bcadd($suma, '1', 10), '0.000000001', 10);
            if ($mine === null || $mine['registros'] !== (int) $row['Registros']
                || bccomp($mine['segundos'], ConstructorReporteMensual::dec($row['Segundos']), 4) !== 0
                || bccomp(ltrim(bcsub($mine['suma'], $suma, 10), '-'), $tolerance, 10) > 0) {
                $problems[] = "Nodo $id.";
            }
        }
        foreach (array_diff_key($sum, $seen) as $id => $_) {
            $problems[] = "Nodo $id sin total.";
        }

        return $problems;
    }

    /** @return array{utc: string, local: string} */
    private function clock(): array
    {
        $row = ($this->swis)(self::CLOCK_SQL)[0] ?? null;
        if (! isset($row['Utc'], $row['Local'])) {
            throw new RuntimeException('Orion no devolvió su reloj.');
        }

        return ['utc' => CarbonImmutable::parse($row['Utc'], 'UTC')->format('Y-m-d H:i:s.v'), 'local' => CarbonImmutable::parse($row['Local'], 'UTC')->format('Y-m-d H:i:s.v')];
    }

    /** @return array<int, array{nombre: ?string, departamento: ?string, ciudad: ?string}> */
    private function inventory(): array
    {
        $nodes = [];
        foreach (($this->swis)(self::NODES_SQL) as $row) {
            $nodes[(int) $row['NodeID']] = ['nombre' => $row['Caption'] ?? null, 'departamento' => $row['Department'] ?? null, 'ciudad' => $row['City'] ?? null];
        }
        if ($nodes === []) {
            throw new RuntimeException('Orion.Nodes no devolvió nodos.');
        }

        return $nodes;
    }

    private static function message(Throwable $e): string
    {
        // RuntimeException/InvalidArgumentException messages are written by SIALU and carry no credentials.
        return $e instanceof RuntimeException || $e instanceof \InvalidArgumentException ? $e->getMessage() : class_basename($e);
    }
}
