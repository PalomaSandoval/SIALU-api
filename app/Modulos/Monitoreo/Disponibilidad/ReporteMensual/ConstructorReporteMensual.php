<?php

namespace App\Modulos\Monitoreo\Disponibilidad\ReporteMensual;

use App\Modulos\Monitoreo\Disponibilidad\CalculadoraDisponibilidadArea;
use InvalidArgumentException;

/**
 * Pure calculation of the monthly report (disp-mensual-v2) from the exact sums of Orion.ResponseTime.
 *
 * Every percentage is time weighted with the same formula, never an average of percentages and never a count:
 *     availability = SUM(Availability × Weight) / SUM(Weight)
 * - Node, day: the records of that node and Orion local day. Day column = drop percentage = 100 − availability.
 * - Node, month: the same records of the whole period, i.e. the day sums added without rounding (each day weighted
 *   by its represented seconds).
 * - Group, area and general (per day and per month): the same sums over all records of their nodes, so each node
 *   weighs by the seconds it represents. Nodes without records are counted as «sin datos» and add nothing.
 * - No records → null («s/d»), never 0 %. Values are rounded half up to three decimals only for presentation.
 * Arithmetic is decimal (bcmath) on the stored sums, so the same stored inputs always give the same digits.
 */
final class ConstructorReporteMensual
{
    public const VERSION = 'disp-mensual-v2';

    public const SOURCE = 'Orion.ResponseTime';

    /** Decimal places of stored sums and of intermediate ratios. */
    public const SUM_SCALE = 10;

    private const RATIO_SCALE = 12;

    /**
     * Area/group labels as in the area report: Department/City compared ignoring case and surrounding spaces, the
     * most frequent spelling shown, blank → null («Sin área» / «Sin grupo»).
     *
     * @param  list<array{node_id:int, departamento:?string, ciudad:?string}>  $nodes
     * @return array<int, array{area: ?string, grupo: ?string}> by node_id
     */
    public static function labels(array $nodes): array
    {
        $areaCounts = [];
        $groupCounts = [];
        foreach ($nodes as $node) {
            [$areaKey, $areaLabel] = CalculadoraDisponibilidadArea::group($node['departamento']);
            [$groupKey, $groupLabel] = CalculadoraDisponibilidadArea::group($node['ciudad']);
            $areaCounts[$areaKey][(string) $areaLabel] = ($areaCounts[$areaKey][(string) $areaLabel] ?? 0) + 1;
            $groupCounts[$areaKey][$groupKey][(string) $groupLabel] = ($groupCounts[$areaKey][$groupKey][(string) $groupLabel] ?? 0) + 1;
        }
        $labels = [];
        foreach ($nodes as $node) {
            [$areaKey] = CalculadoraDisponibilidadArea::group($node['departamento']);
            [$groupKey] = CalculadoraDisponibilidadArea::group($node['ciudad']);
            $labels[$node['node_id']] = [
                'area' => CalculadoraDisponibilidadArea::label($areaCounts[$areaKey]),
                'grupo' => CalculadoraDisponibilidadArea::label($groupCounts[$areaKey][$groupKey]),
            ];
        }

        return $labels;
    }

    /**
     * @param  list<array{node_id:int, nombre:?string, area:?string, grupo:?string}>  $nodes  inventory of the calculation
     * @param  list<array{node_id:int, dia:int, registros:int, suma:string, segundos:string}>  $days  one row per node and
     *     local day with records (sums as decimal strings)
     * @return array{nodos: list<array>, resumen: list<array>}
     */
    public static function build(array $nodes, array $days, int $daysInMonth): array
    {
        $byNode = [];
        foreach ($days as $d) {
            if ($d['dia'] < 1 || $d['dia'] > $daysInMonth) {
                throw new InvalidArgumentException("Nodo {$d['node_id']}: día {$d['dia']} fuera del mes.");
            }
            if ($d['registros'] <= 0 || bccomp(self::dec($d['segundos']), '0', self::SUM_SCALE) <= 0 || bccomp(self::dec($d['suma']), '0', self::SUM_SCALE) < 0) {
                throw new InvalidArgumentException("Nodo {$d['node_id']}, día {$d['dia']}: sumas no válidas.");
            }
            if (isset($byNode[$d['node_id']][$d['dia']])) {
                throw new InvalidArgumentException("Nodo {$d['node_id']}, día {$d['dia']}: repetido.");
            }
            $byNode[$d['node_id']][$d['dia']] = ['registros' => (int) $d['registros'], 'suma' => self::dec($d['suma']), 'segundos' => self::dec($d['segundos'])];
        }
        $ids = array_column($nodes, 'node_id');
        if (count($ids) !== count(array_unique($ids))) {
            throw new InvalidArgumentException('NodeID repetido en el inventario.');
        }
        if (($extra = array_diff(array_keys($byNode), $ids)) !== []) {
            throw new InvalidArgumentException('Días de nodos fuera del inventario: '.implode(', ', $extra).'.');
        }

        usort($nodes, fn ($a, $b) => self::compare($a, $b));
        $rows = [];
        foreach ($nodes as $node) {
            $nodeDays = $byNode[$node['node_id']] ?? [];
            $total = self::sum($nodeDays);
            $cells = [];
            for ($day = 1; $day <= $daysInMonth; $day++) {
                $cells[$day] = isset($nodeDays[$day]) ? self::drop($nodeDays[$day]['suma'], $nodeDays[$day]['segundos']) : null;
            }
            $rows[] = [
                'node_id' => $node['node_id'], 'nombre' => $node['nombre'], 'area' => $node['area'], 'grupo' => $node['grupo'],
                'estado' => $total['registros'] > 0 ? 'CON_DATOS' : 'SIN_DATOS',
                'registros' => $total['registros'], 'suma' => $total['registros'] > 0 ? $total['suma'] : null,
                'segundos' => $total['registros'] > 0 ? $total['segundos'] : null,
                'disponibilidad' => $total['registros'] > 0 ? self::availability($total['suma'], $total['segundos']) : null,
                'caida_por_dia' => $cells,
            ];
        }

        $summary = [self::summary('GENERAL', null, null, $rows, $byNode, $daysInMonth)];
        $byArea = [];
        foreach ($rows as $row) {
            $byArea[$row['area'] ?? "\0"][$row['grupo'] ?? "\0"][] = $row;
        }
        foreach ($byArea as $groups) {
            $areaRows = array_merge(...array_values($groups));
            $summary[] = self::summary('AREA', $areaRows[0]['area'], null, $areaRows, $byNode, $daysInMonth);
            foreach ($groups as $groupRows) {
                $summary[] = self::summary('GRUPO', $groupRows[0]['area'], $groupRows[0]['grupo'], $groupRows, $byNode, $daysInMonth);
            }
        }
        foreach ($summary as $i => &$s) {
            $s['orden'] = $i;
        }

        return ['nodos' => $rows, 'resumen' => $summary];
    }

    /** Availability % (SUM(A·W) / SUM(W)) rounded half up to three decimals, e.g. "66.315". */
    public static function availability(string $weightedSum, string $seconds): string
    {
        return self::round3(self::ratio($weightedSum, $seconds));
    }

    /** Drop % of a day: 100 − SUM(A·W) / SUM(W), unrounded until presentation, e.g. "44.220". */
    public static function drop(string $weightedSum, string $seconds): string
    {
        return self::round3(bcsub('100', self::ratio($weightedSum, $seconds), self::RATIO_SCALE));
    }

    /** Normalizes a decimal (string from the database/driver, or a float from SWIS) to SUM_SCALE places. */
    public static function dec(mixed $value): string
    {
        if (is_float($value) || is_int($value)) {
            if (! is_finite((float) $value)) {
                throw new InvalidArgumentException('Valor numérico no finito.');
            }
            $value = sprintf('%.'.self::SUM_SCALE.'F', $value);
        }
        $text = trim((string) $value);
        if (! preg_match('/^-?(\d*)(\.\d*)?$/', $text) || ! preg_match('/\d/', $text)) {
            throw new InvalidArgumentException('Valor decimal no reconocido: '.var_export($value, true).'.');
        }

        return bcadd($text, '0', self::SUM_SCALE);
    }

    /** The stored decimal(6,3) presentation value as "d.ddd". */
    public static function fixed3(mixed $value): ?string
    {
        return $value === null ? null : bcadd(self::dec($value), '0', 3);
    }

    private static function ratio(string $weightedSum, string $seconds): string
    {
        if (bccomp($seconds, '0', self::SUM_SCALE) <= 0) {
            throw new InvalidArgumentException('Segundos representados no positivos.');
        }
        $ratio = bcdiv($weightedSum, $seconds, self::RATIO_SCALE);

        // Availability is 0..100 per record, so the weighted mean is too; clamp float noise of Orion's sums.
        return bccomp($ratio, '100', self::RATIO_SCALE) > 0 ? '100' : (bccomp($ratio, '0', self::RATIO_SCALE) < 0 ? '0' : $ratio);
    }

    /** Half up to three decimals (inputs are 0..100). */
    private static function round3(string $value): string
    {
        return bcadd($value, '0.0005', 3);
    }

    /** @return array{registros:int, suma:string, segundos:string} */
    private static function sum(array $days): array
    {
        $out = ['registros' => 0, 'suma' => '0', 'segundos' => '0'];
        foreach ($days as $d) {
            $out['registros'] += $d['registros'];
            $out['suma'] = bcadd($out['suma'], $d['suma'], self::SUM_SCALE);
            $out['segundos'] = bcadd($out['segundos'], $d['segundos'], self::SUM_SCALE);
        }

        return $out;
    }

    private static function summary(string $level, ?string $area, ?string $group, array $rows, array $byNode, int $daysInMonth): array
    {
        $month = ['registros' => 0, 'suma' => '0', 'segundos' => '0'];
        $withData = 0;
        foreach ($rows as $row) {
            if ($row['registros'] > 0) {
                $withData++;
                $month['registros'] += $row['registros'];
                $month['suma'] = bcadd($month['suma'], $row['suma'], self::SUM_SCALE);
                $month['segundos'] = bcadd($month['segundos'], $row['segundos'], self::SUM_SCALE);
            }
        }
        $cells = [];
        for ($day = 1; $day <= $daysInMonth; $day++) {
            $dayRows = array_values(array_filter(array_map(fn ($r) => $byNode[$r['node_id']][$day] ?? null, $rows)));
            $total = self::sum($dayRows);
            $cells[$day] = $total['registros'] > 0 ? self::drop($total['suma'], $total['segundos']) : null;
        }

        return [
            'nivel' => $level, 'area' => $area, 'grupo' => $group,
            'total_nodos' => count($rows), 'con_datos' => $withData, 'sin_datos' => count($rows) - $withData,
            'suma' => $withData > 0 ? $month['suma'] : null, 'segundos' => $withData > 0 ? $month['segundos'] : null,
            'disponibilidad' => $withData > 0 ? self::availability($month['suma'], $month['segundos']) : null,
            'caida_por_dia' => $cells,
        ];
    }

    /** Area, group, node name, NodeID; null labels last. */
    public static function compare(array $a, array $b): int
    {
        return CalculadoraDisponibilidadArea::compareLabels($a['area'], $b['area'])
            ?: CalculadoraDisponibilidadArea::compareLabels($a['grupo'], $b['grupo'])
            ?: CalculadoraDisponibilidadArea::compareLabels($a['nombre'], $b['nombre'])
            ?: $a['node_id'] <=> $b['node_id'];
    }
}
