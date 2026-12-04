<?php

/**
 * Monthly report v2 (Orion.ResponseTime). PHPUnit is not installed; plain PHP, exits 1 on failure.
 *
 *   php tests/Monthly/MonthlyReportResponseTimeTest.php           pure calculation, no database, no Orion
 *   php tests/Monthly/MonthlyReportResponseTimeTest.php --db      also: the stored report of 2026-10 (node 153), its
 *                                                                 hash, and that the API JSON and PDF rows show the
 *                                                                 same values (read only)
 *   php tests/Monthly/MonthlyReportResponseTimeTest.php --orion   also: node 153 / 2026-10 straight from Orion (read only)
 */

use App\Services\Availability\Monthly\MonthlyCalculationRepository;
use App\Services\Availability\Monthly\MonthlyCalculationRunner;
use App\Services\Availability\Monthly\MonthlyReportBuilder as B;
use App\Services\Availability\Monthly\MonthlyReportCharts as Charts;
use App\Services\Availability\Monthly\MonthlyReportPdf;
use App\Services\Availability\Monthly\MonthlyReportScope;
use App\Services\Availability\Monthly\MonthlyReportService;
use App\Services\Availability\Monthly\MonthlyReportTemplate;
use Carbon\CarbonImmutable;

require __DIR__.'/../../vendor/autoload.php';

$failures = 0;
function check(string $name, mixed $expected, mixed $actual): void
{
    global $failures;
    $ok = $expected === $actual;
    $failures += $ok ? 0 : 1;
    echo ($ok ? 'OK   ' : 'FAIL ').$name.($ok ? '' : ' — esperado '.var_export($expected, true).', obtenido '.var_export($actual, true))."\n";
}

/** Group «SITE» of «CERT-Servers» with $count nodes: varied availability, every 9th node without records. */
function manyNodesReport(int $count): array
{
    $nodes = [];
    $days = [];
    for ($i = 1; $i <= $count; $i++) {
        $nodes[] = ['node_id' => 1000 + $i, 'nombre' => match ($i % 5) {
            0 => sprintf('Respaldo Campus II-%02d', $i), 1 => sprintf('SRV-CERT-APP-%03d', $i), default => sprintf('srv-web%02d', $i),
        }, 'area' => 'CERT-Servers', 'grupo' => 'SITE'];
        if ($i % 9 === 0) {
            continue;
        }
        for ($d = 1; $d <= 30; $d++) {
            $available = $d === ($i % 30) + 1 ? 86400 - 37 * ($i % 23) * 10 : 86400;
            $days[] = ['node_id' => 1000 + $i, 'dia' => $d, 'registros' => 1, 'suma' => B::dec($available * 100), 'segundos' => B::dec(86400)];
        }
    }
    $report = ['mes' => '2026-11', 'dias_mes' => 30, 'provisional' => false, 'calculo' => [
        'reloj_orion' => ['utc' => '2026-12-01T06:00:00Z', 'local' => '2026-12-01 00:00:00'],
        'conteos' => ['total' => $count, 'con_datos' => $count - intdiv($count, 9), 'sin_datos' => intdiv($count, 9)],
    ]] + B::build($nodes, $days, 30);
    $report['dias'] = array_map(fn ($d) => ['dia' => $d, 'estado' => 'completo'], range(1, 30));

    return $report;
}

/** Filled bars of a chart (rects without a stroke, excluding the white axis-break mask). */
function bars(string $svg, bool $withX = false): array
{
    preg_match_all('/<rect x="([\d.]+)" y="[^"]+" width="([\d.]+)" height="([\d.]+)" fill="(#[0-9A-Fa-f]{6})"\/>/', $svg, $m, PREG_SET_ORDER);

    return array_values(array_filter($m, fn ($r) => strtolower($r[4]) !== '#ffffff'));
}

function barCount(string $svg): int
{
    return count(bars($svg));
}

/** Horizontal bars: every bar starts at the left edge of its column (one left edge per column, at most five). */
function barColumns(string $svg): int
{
    $starts = array_unique(array_map(fn ($r) => (string) $r[1], bars($svg, true)));

    return str_contains($svg, '>Disponibilidad (%)</text>') ? 0 : count($starts);
}

/** Node name lines (normal weight, text color) of the charts, in order, without spaces. */
function nodeNames(array $charts): string
{
    $names = '';
    foreach ($charts as $chart) {
        foreach (simplexml_load_string($chart['svg'])->text as $t) {
            if ((string) $t['fill'] === '#1f2933' && (string) $t['font-weight'] !== 'bold') {
                $names .= str_replace(' ', '', (string) $t);
            }
        }
    }

    return $names;
}

/**
 * Overlapping or out-of-canvas text boxes of a chart (Arial metrics of MonthlyReportCharts::textWidth). Horizontal
 * text and text rotated −90° are measured; the rotated y-axis title is left out.
 *
 * @return list<string>
 */
function textCollisions(array $chart): array
{
    $boxes = [];
    foreach (simplexml_load_string($chart['svg'])->text as $t) {
        $text = (string) $t;
        if ($text === 'Disponibilidad (%)') {
            continue;
        }
        $size = (float) $t['font-size'];
        $w = Charts::textWidth($text, $size, (string) $t['font-weight'] === 'bold');
        $x0 = match ((string) $t['text-anchor']) { 'middle' => -$w / 2, 'end' => -$w, default => 0.0 };
        if (preg_match('/translate\(([\d.-]+) ([\d.-]+)\) rotate\(-90\)/', (string) $t['transform'], $m)) {
            $box = [(float) $m[1] - 0.72 * $size, (float) $m[2] - $x0 - $w, (float) $m[1] + 0.2 * $size, (float) $m[2] - $x0];
        } else {
            $x = (float) $t['x'] + $x0;
            $box = [$x, (float) $t['y'] - 0.72 * $size, $x + $w, (float) $t['y'] + 0.2 * $size];
        }
        $boxes[] = [$text, $box];
    }
    $problems = [];
    foreach ($boxes as $i => [$text, $a]) {
        if ($a[0] < -0.5 || $a[1] < -0.5 || $a[2] > $chart['width'] + 0.5 || $a[3] > $chart['height'] + 0.5) {
            $problems[] = "fuera: {$text}";
        }
        for ($j = $i + 1; $j < count($boxes); $j++) {
            $b = $boxes[$j][1];
            if (min($a[2], $b[2]) - max($a[0], $b[0]) > 0.3 && min($a[3], $b[3]) - max($a[1], $b[1]) > 0.3) {
                $problems[] = "{$text} × {$boxes[$j][0]}";
            }
        }
    }

    return $problems;
}

/** Node 153, 2026-10: daily rows of Orion.ResponseTime (Weight 86400 each) as Orion returned them. */
function node153Days(): array
{
    $days = [];
    for ($d = 1; $d <= 31; $d++) {
        $suma = match (true) { $d <= 20 => 8640000, $d === 21 => 4819354.98046875, default => 0 };
        $days[] = ['node_id' => 153, 'dia' => $d, 'registros' => $d === 21 ? 30 : 1, 'suma' => B::dec($suma), 'segundos' => B::dec(86400)];
    }

    return $days;
}

// 1. Node 153, October 2026.
$nodes = [['node_id' => 153, 'nombre' => 'SITE-153', 'area' => 'CERT', 'grupo' => 'SITE']];
$r = B::build($nodes, node153Days(), 31);
$n = $r['nodos'][0];
check('153: disponibilidad mensual', '66.315', $n['disponibilidad']);
check('153: caída días 1-20 = 0', array_fill(1, 20, '0.000'), array_slice($n['caida_por_dia'], 0, 20, true));
check('153: caída día 21', '44.220', $n['caida_por_dia'][21]);
check('153: caída días 22-31 = 100', array_fill(22, 10, '100.000'), array_slice($n['caida_por_dia'], 21, 10, true));
check('PDF: 0 % de caída → celda vacía', '', MonthlyReportPdf::dailyAvailability('0.000'));
check('PDF: 44.220 % de caída → 55.7 sin redondear', '55.7', MonthlyReportPdf::dailyAvailability('44.220'));
check('PDF: 100 % de caída → 0.0 de disponibilidad', '0.0', MonthlyReportPdf::dailyAvailability('100.000'));
check('PDF: interrupción breve se trunca a un decimal', '99.9', MonthlyReportPdf::dailyAvailability('0.004'));
check('PDF: sin registros → s/d', 's/d', MonthlyReportPdf::dailyAvailability(null));
check('PDF: disponibilidad mensual de 100% → visible', '100.000%', MonthlyReportPdf::tablePercent('100.000'));
$pdf153 = array_values(array_filter(MonthlyReportPdf::rows(['dias_mes' => 31] + $r), fn ($row) => $row['node_id'] === 153))[0];
check('PDF: fila diaria y disponibilidad mensual del nodo 153', ['', '55.7', '0.0', '66.315%'],
    [$pdf153['values'][3], $pdf153['values'][23], $pdf153['values'][24], end($pdf153['values'])]);
check('153: segundos del mes', B::dec(2678400), $n['segundos']);
check('153: resumen grupo = nodo', '66.315', $r['resumen'][2]['disponibilidad']);
check('153: mensual = días ponderados sin redondear', $n['disponibilidad'],
    B::availability(array_reduce(node153Days(), fn ($c, $d) => bcadd($c, $d['suma'], 10), '0'), B::dec(2678400)));

// 2. No records → s/d (null), never 0 %; a node without records is «sin datos» and adds nothing.
$r = B::build([['node_id' => 1, 'nombre' => 'A', 'area' => 'X', 'grupo' => 'G'], ['node_id' => 2, 'nombre' => 'B', 'area' => 'X', 'grupo' => 'G']],
    [['node_id' => 1, 'dia' => 2, 'registros' => 1, 'suma' => B::dec(4320000), 'segundos' => B::dec(86400)]], 30);
check('sin registros en el día → null', null, $r['nodos'][0]['caida_por_dia'][1]);
check('día con 50 % disponible → 50 % caída', '50.000', $r['nodos'][0]['caida_por_dia'][2]);
check('nodo sin registros → sin datos', ['SIN_DATOS', null], [$r['nodos'][1]['estado'], $r['nodos'][1]['disponibilidad']]);
check('resumen sin días con datos → null', null, $r['resumen'][0]['caida_por_dia'][3]);
check('resumen: conteos', [2, 1, 1], [$r['resumen'][0]['total_nodos'], $r['resumen'][0]['con_datos'], $r['resumen'][0]['sin_datos']]);
check('resumen: nodo sin datos no entra', '50.000', $r['resumen'][0]['disponibilidad']);

// 3. Summaries are weighted by represented seconds, not averages of percentages: a node with a full day at 100 %
//    and a node with only 2 h (7200 s) at 0 % → (8640000 + 0) / (86400 + 7200) = 92.308 %, not 50 %.
$r = B::build([['node_id' => 1, 'nombre' => 'A', 'area' => 'X', 'grupo' => 'G'], ['node_id' => 2, 'nombre' => 'B', 'area' => 'X', 'grupo' => 'H']],
    [['node_id' => 1, 'dia' => 1, 'registros' => 720, 'suma' => B::dec(8640000), 'segundos' => B::dec(86400)],
        ['node_id' => 2, 'dia' => 1, 'registros' => 60, 'suma' => B::dec(0), 'segundos' => B::dec(7200)]], 30);
check('general ponderado por segundos', '92.308', $r['resumen'][0]['disponibilidad']);
check('caída del día del área ponderada', '7.692', $r['resumen'][1]['caida_por_dia'][1]);
check('orden de resúmenes', ['GENERAL', 'AREA', 'GRUPO', 'GRUPO'], array_column($r['resumen'], 'nivel'));

// 4. Rounding half up only at presentation; clamping of float noise.
check('redondeo 2/3', '66.667', B::availability('2', '0.03'));
check('ruido > 100 se acota', '100.000', B::availability('8640000.0000001', '86400'));
check('caída complementaria', '33.333', B::drop('2', '0.03'));

// 5. Day sums vs period totals (same records).
$rows = [['NodeID' => 9, 'SumaPonderada' => 100.5, 'Segundos' => 120, 'Registros' => 1], ['NodeID' => 9, 'SumaPonderada' => 50, 'Segundos' => 120, 'Registros' => 1]];
check('totales coinciden', [], MonthlyCalculationRunner::compareTotals($rows, [['NodeID' => 9, 'SumaPonderada' => 150.5, 'Segundos' => 240, 'Registros' => 2]]));
check('totales no coinciden', ['Nodo 9.'], MonthlyCalculationRunner::compareTotals($rows, [['NodeID' => 9, 'SumaPonderada' => 150.5, 'Segundos' => 360, 'Registros' => 3]]));

// 6. The SWQL: Orion local day, weighted sums, UTC limits.
$sql = MonthlyCalculationRunner::daysQuery(CarbonImmutable::parse('2025-12-01 06:00:00', 'UTC'), CarbonImmutable::parse('2026-01-01 06:00:00', 'UTC'));
check('SWQL por día local', true, str_contains($sql, "DATETRUNC('day', TOLOCAL(rt.ObservationTimestamp))") && str_contains($sql, 'SUM(rt.Availability * rt.Weight)')
    && str_contains($sql, "rt.ObservationTimestamp >= '2025-12-01T06:00:00.000'") && str_contains($sql, "rt.ObservationTimestamp < '2026-01-01T06:00:00.000'"));

// 7. PDF scope (área, grupo, nodo): validated against the report, only the stored rows of the scope, scoped figures.
$scopeReport = ['mes' => '2026-11', 'dias_mes' => 30, 'provisional' => false, 'calculo' => [
    'reloj_orion' => ['utc' => '2026-12-01T06:00:00Z', 'local' => '2026-12-01 00:00:00'], 'conteos' => ['total' => 5, 'con_datos' => 2, 'sin_datos' => 3],
]] + B::build([
    ['node_id' => 1, 'nombre' => 'A1', 'area' => 'CCTV', 'grupo' => 'SITE'], ['node_id' => 2, 'nombre' => 'A2', 'area' => 'CCTV', 'grupo' => 'SITE'],
    ['node_id' => 3, 'nombre' => 'B1', 'area' => 'CCTV', 'grupo' => null], ['node_id' => 4, 'nombre' => 'C1', 'area' => 'Sin área', 'grupo' => 'SITE'],
    ['node_id' => 5, 'nombre' => 'D1', 'area' => null, 'grupo' => 'SITE'],
], [['node_id' => 1, 'dia' => 1, 'registros' => 1, 'suma' => B::dec(4320000), 'segundos' => B::dec(86400)],
    ['node_id' => 5, 'dia' => 2, 'registros' => 1, 'suma' => B::dec(8640000), 'segundos' => B::dec(86400)]], 30);
$scoped = fn (array $q) => MonthlyReportScope::fromQuery($q, $scopeReport);
$names = fn (MonthlyReportScope $sc) => array_map(fn ($row) => $row['node_id'] ?? $row['nivel'].':'.$row['values'][0].'/'.$row['values'][1], MonthlyReportPdf::rows($sc->apply($scopeReport)));
$rejects = function (array $q) use ($scoped): bool {
    try { $scoped($q); return false; } catch (InvalidArgumentException) { return true; }
};
check('alcance general = todas las filas', MonthlyReportPdf::rows($scopeReport), MonthlyReportPdf::rows(MonthlyReportScope::fromQuery([], $scopeReport)->apply($scopeReport)));
$coloredRows = MonthlyReportPdf::rows($scopeReport, true);
check('PDF general: cada área usa el color de su serie', ['374E55', 'DF8F44', '00A1D5'],
    array_values(array_map(fn ($row) => $row['fill'], array_filter($coloredRows, fn ($row) => $row['nivel'] === 'AREA'))));
check('PDF general: todos los grupos siguen verdes', ['D9ECE6'],
    array_values(array_unique(array_map(fn ($row) => $row['fill'], array_filter($coloredRows, fn ($row) => $row['nivel'] === 'GRUPO')))));
check('PDF general: DRT Telefonía conserva el color especial de la gráfica', 'C0267A', Charts::areaColor(4, 'DRT Telefonía'));
$area = $scoped(['alcance' => 'area', 'area' => '["CCTV"]']);
check('PDF: Solo áreas conserva únicamente las filas de áreas', ['AREA', 'AREA', 'AREA'],
    array_column(MonthlyReportPdf::rows(MonthlyReportPdf::tableReport($scopeReport, $scoped([]), 'areas')), 'nivel'));
check('PDF: Explorar un área conserva únicamente sus grupos', ['GRUPO', 'GRUPO'],
    array_column(MonthlyReportPdf::rows(MonthlyReportPdf::tableReport($scopeReport, $area, 'grupos')), 'nivel'));
check('PDF sin gráficas: el título distingue reporte completo, solo áreas y filtros',
    ['Reporte completo: áreas, grupos y nodos', 'Reporte por áreas', 'Disponibilidad diaria de los grupos del área CCTV',
        'Reporte de nodos del grupo SITE (Área: CCTV)', 'Reporte del nodo A2 (#2)'],
    [MonthlyReportPdf::detailTitle($scoped([])), MonthlyReportPdf::detailTitle($scoped([]), 'areas'),
        MonthlyReportPdf::detailTitle($area, 'grupos'),
        MonthlyReportPdf::detailTitle($scoped(['alcance' => 'grupo', 'area' => '["CCTV"]', 'grupo' => '["SITE"]'])),
        MonthlyReportPdf::detailTitle($scoped(['alcance' => 'nodo', 'area' => '["CCTV"]', 'grupo' => '["SITE"]', 'nodo' => '2']))]);
check('PDF: rechaza una tabla incompatible con el alcance', true, (function () use ($scopeReport, $area): bool {
    try { MonthlyReportPdf::tableReport($scopeReport, $area, 'areas'); return false; } catch (InvalidArgumentException) { return true; }
})());
check('alcance área: resumen del área, sus grupos y nodos', ['AREA:CCTV/', 'GRUPO:CCTV/SITE', 1, 2, 'GRUPO:CCTV/Sin grupo', 3], $names($area));
check('alcance área: conteos del área', ['total' => 3, 'con_datos' => 1, 'sin_datos' => 2], $area->counts());
check('alcance área: etiquetas y cifra del área', ['Nodos del área', '3', 'DISPONIBILIDAD DEL ÁREA', MonthlyReportPdf::percent($area->area['disponibilidad'], 'Sin datos')],
    array_map(fn ($k) => MonthlyReportPdf::fields($scopeReport, $area)[$k], ['etiquetaNodos', 'NumeroNodos', 'etiquetaDisponibilidad', 'disponibilidadGeneral']));
check('alcance área: encabezado del PDF', 'Disponibilidad diaria de los grupos del área CCTV',
    MonthlyReportPdf::fields($scopeReport, $area)['alcance']);
check('alcance general: cifras y encabezado completo', ['Nodos Totales', '5', '2', 'DISPONIBILIDAD GENERAL', 'Reporte completo: áreas, grupos y nodos'],
    array_map(fn ($k) => MonthlyReportPdf::fields($scopeReport)[$k], ['etiquetaNodos', 'NumeroNodos', 'NodosDisponibles', 'etiquetaDisponibilidad', 'alcance']));
check('encabezados del PDF: todos los niveles usan el título de la vista', true,
    MonthlyReportPdf::fields($scopeReport, $scoped([]), 'areas')['alcance'] === 'Reporte por áreas'
    && MonthlyReportPdf::fields($scopeReport, $area)['alcance'] === MonthlyReportPdf::detailTitle($area)
    && MonthlyReportPdf::fields($scopeReport, $scoped(['alcance' => 'grupo', 'area' => '["CCTV"]', 'grupo' => '["SITE"]']))['alcance']
        === 'Reporte de nodos del grupo SITE (Área: CCTV)'
    && MonthlyReportPdf::fields($scopeReport, $scoped(['alcance' => 'nodo', 'area' => '["CCTV"]', 'grupo' => '["SITE"]', 'nodo' => '2']))['alcance']
        === 'Reporte del nodo A2 (#2)');
check('alcance grupo nulo («Sin grupo») distinto del texto', [3], array_values(array_filter($names($scoped(['alcance' => 'grupo', 'area' => '["CCTV"]', 'grupo' => '[null]'])), 'is_int')));
check('área nula vs área llamada «Sin área»', [[5], [4]], [array_values(array_filter($names($scoped(['alcance' => 'area', 'area' => '[null]'])), 'is_int')),
    array_values(array_filter($names($scoped(['alcance' => 'area', 'area' => '["Sin área"]'])), 'is_int'))]);
$node = $scoped(['alcance' => 'nodo', 'area' => '["CCTV"]', 'grupo' => '["SITE"]', 'nodo' => '2']);
check('alcance nodo: área y grupo como contexto + nodo', ['AREA:CCTV/', 'GRUPO:CCTV/SITE', 2], $names($node));
check('alcance nodo: conteos y cifra del nodo', [['total' => 1, 'con_datos' => 0, 'sin_datos' => 1], 'Sin datos', 'DISPONIBILIDAD DEL NODO'],
    [$node->counts(), MonthlyReportPdf::fields($scopeReport, $node)['disponibilidadGeneral'], MonthlyReportPdf::fields($scopeReport, $node)['etiquetaDisponibilidad']]);
check('alcance: descripción y nombre de archivo', ['Área: CCTV · Grupo: SITE · Nodo: A2 (#2)', 'Estadisticas de los enlaces y nodos noviembre del 2026.pdf'],
    [$node->description(), MonthlyReportPdf::filename($scopeReport)]);
check('alcance: rechazos', array_fill(0, 10, true), array_map($rejects, [
    ['alcance' => 'todo'], ['alcance' => 'area'], ['alcance' => 'area', 'area' => 'CCTV'], ['alcance' => 'area', 'area' => '["NOEXISTE"]'],
    ['alcance' => 'grupo', 'area' => '["CCTV"]', 'grupo' => '["NOEXISTE"]'], ['alcance' => 'grupo', 'area' => '[null]', 'grupo' => '[null]'],
    ['alcance' => 'nodo', 'area' => '["CCTV"]', 'grupo' => '["SITE"]', 'nodo' => '3'], ['alcance' => 'nodo', 'area' => '["CCTV"]', 'grupo' => '["SITE"]', 'nodo' => '-1'],
    ['area' => '["CCTV"]'], ['alcance' => 'area', 'area' => '["CCTV"]', 'nodo' => '1'],
]));

// 8. PDF charts: same series, values and scale as the page; nothing recalculated.
check('escala: igual que la página (55.78 → 50–100)', [50.0, 100.0, true], [Charts::scale(['55.780'])['lower'], end(Charts::scale(['55.780'])['ticks']), Charts::scale(['55.780'])['zoomed']]);
check('escala: 92.311 → límite 91.5 y marcas de 2 en 2', [91.5, 92.0, 94.0, 96.0, 98.0, 100.0], Charts::scale(['92.311', '100.000'])['ticks']);
check('escala: el límite inferior conserva su decimal', 1, Charts::scale(['92.311', '100.000'])['decimals']);
check('escala: cerca de 0% o sin datos → 0–100', [false, false], [Charts::scale(['3.000'])['zoomed'], Charts::scale([])['zoomed']]);
$all100 = Charts::scale(['100.000']);
check('escala: todo en 100% → ampliada bajo 100', true, $all100['lower'] > 99 && $all100['lower'] < 100 && end($all100['ticks']) === 100.0);
$scopeReport['dias'] = array_map(fn ($d) => ['dia' => $d, 'estado' => 'completo'], range(1, 30));
[$title, $series] = Charts::lineSeries($scopeReport, MonthlyReportScope::general());
check('gráfica general: una serie por área, en orden', ['Disponibilidad diaria por área', ['CCTV', 'Sin área', 'Sin área']],
    [$title, array_column($series, 'name')]);
[$title, $series] = Charts::lineSeries($scopeReport, $area);
check('gráfica de área: mismo encabezado y una serie por grupo',
    ['Disponibilidad diaria de los grupos del área CCTV', ['SITE', 'Sin grupo'], '50.000', null, $area->area['disponibilidad']],
    [$title, array_column($series, 'name'), $series[0]['days'][1], $series[1]['days'][1], $area->area['disponibilidad']]);
[$title, $series] = Charts::lineSeries($scopeReport, $node);
check('gráfica de nodo: una serie, mensual guardado', ['Disponibilidad diaria de CCTV › SITE › A2', ['A2 (#2)'], [null]], [$title, array_column($series, 'name'), array_column($series, 'monthly')]);
$charts = Charts::build($scopeReport, $node);
check('gráfica sin datos: lo indica', [1, true], [count($charts), str_contains($charts[0]['svg'], 'Sin datos: ninguna serie tiene registros')]);
$areaCharts = Charts::build($scopeReport, $area);
check('PDF área: líneas y barras de sus grupos', [2, true],
    [count($areaCharts), str_contains($areaCharts[1]['svg'], 'Disponibilidad mensual de los grupos de CCTV')]);
check('PDF área: el título no se repite dentro de la gráfica', false,
    str_contains($areaCharts[0]['svg'], 'Disponibilidad diaria de los grupos del área CCTV'));
$groupCharts = Charts::build($scopeReport, $scoped(['alcance' => 'grupo', 'area' => '["CCTV"]', 'grupo' => '["SITE"]']));
check('PDF grupo: solo barras de sus nodos', [1, true, false],
    [count($groupCharts), str_contains($groupCharts[0]['svg'], 'Disponibilidad mensual de los nodos del grupo SITE del área CCTV'),
        str_contains($groupCharts[0]['svg'], 'Disponibilidad diaria')]);
check('SVG de barras por área y grupo válido', [true, true],
    [simplexml_load_string($areaCharts[1]['svg']) !== false, simplexml_load_string($groupCharts[0]['svg']) !== false]);
check('PDF grupo: barras horizontales en una columna, valor guardado y «Sin datos» sin barra', [1, true, 1, 1],
    [barColumns($groupCharts[0]['svg']), str_contains($groupCharts[0]['svg'], '>50.000%</text>'),
        substr_count($groupCharts[0]['svg'], '>Sin datos</text>'), barCount($groupCharts[0]['svg'])]);
check('PDF grupo: textos sin encimarse ni salir del lienzo', [], textCollisions($groupCharts[0]));
check('PDF área: conserva sus barras horizontales en bloques de 14', [1, 1], [count($areaCharts) - 1, barColumns($areaCharts[1]['svg'])]);

// 8b. A group with many nodes: one chart on one sheet (columns if needed); stored values, no-data, no overlap.
foreach ([14 => [1, Charts::NODE_BARS_FIRST_PAGE], 46 => [2, Charts::NODE_BARS_FIRST_PAGE], 150 => [5, Charts::NODE_BARS_PAGE]]
    as $count => [$maxColumns, $maxHeight]) {
    $big = manyNodesReport($count);
    $bigScope = MonthlyReportScope::fromQuery(['alcance' => 'grupo', 'area' => '["CERT-Servers"]', 'grupo' => '["SITE"]'], $big);
    $bigCharts = Charts::build($big, $bigScope);
    $svg = $bigCharts[0]['svg'];
    $withData = array_values(array_filter($big['nodos'], fn ($n) => $n['disponibilidad'] !== null));
    check("grupo de {$count} nodos: una sola gráfica de barras horizontales, hasta {$maxColumns} columna(s)", [1, true],
        [count($bigCharts), barColumns($svg) >= 1 && barColumns($svg) <= $maxColumns]);
    check("grupo de {$count} nodos: cabe en una hoja", true, $bigCharts[0]['height'] <= $maxHeight);
    check("grupo de {$count} nodos: letra legible", true,
        min(array_map(fn ($t) => (float) $t['font-size'], iterator_to_array(simplexml_load_string($svg)->text, false))) >= Charts::NODE_BARS_MIN_FONT);
    check("grupo de {$count} nodos: una barra por nodo con datos y «Sin datos» para el resto", [count($withData), $count - count($withData)],
        [barCount($svg), substr_count($svg, '>Sin datos</text>')]);
    check("grupo de {$count} nodos: cada porcentaje guardado aparece tal cual", true,
        array_reduce($withData, fn ($ok, $n) => $ok && substr_count($svg, '>'.$n['disponibilidad'].'%</text>')
            === count(array_filter($withData, fn ($m) => $m['disponibilidad'] === $n['disponibilidad'])), true));
    check("grupo de {$count} nodos: todos los nombres completos, en orden", implode('', array_map(fn ($n) => str_replace(' ', '', $n['nombre']), $big['nodos'])),
        nodeNames($bigCharts));
    check("grupo de {$count} nodos: textos sin encimarse ni salir del lienzo, SVG válido", [[], true],
        [textCollisions($bigCharts[0]), simplexml_load_string($svg) !== false]);
}
$charts = Charts::build($scopeReport, MonthlyReportScope::general());
check('general: líneas + una fila de mini gráficas por cada tres áreas (incluida «Sin área» nula)', 2, count($charts));
check('PDF: sin nota redundante bajo la gráfica', false,
    str_contains($charts[0]['svg'], 'Valores diarios y mensuales tomados del cálculo guardado'));
$template = new MonthlyReportTemplate(__DIR__.'/../../resources/reports/Plantilla Reporte Mensual.docx');
$templateArchive = new ZipArchive;
$templateArchive->open(__DIR__.'/../../resources/reports/Plantilla Reporte Mensual.docx');
$templateXml = $templateArchive->getFromName('word/document.xml');
$templateArchive->close();
check('PDF: la plantilla no conserva la leyenda Resumen del área', false,
    is_string($templateXml) && str_contains($templateXml, 'Resumen del área'));
$areasTemplate = new MonthlyReportTemplate(__DIR__.'/../../resources/reports/Plantilla Reporte Mensual.docx');
$areasTemplate->setHeaderTitle('REPORTE MENSUAL DE DISPONIBILIDAD POR ÁREAS.');
$areasTemplate->setHeaderScopeColor();
$areasTemplate->removeNodeCountRows();
$areasTemplate->setValues(['alcance' => 'Reporte por áreas']);
$areasTemplate->deleteParagraph('GRAFICAS');
$areasDocxPath = tempnam(sys_get_temp_dir(), 'sialu-areas-title-');
$areasTemplate->saveAs($areasDocxPath);
unset($areasTemplate);
$areasArchive = new ZipArchive;
$areasArchive->open($areasDocxPath);
$areasHeaderXml = $areasArchive->getFromName('word/header1.xml');
$areasDocumentXml = $areasArchive->getFromName('word/document.xml');
$areasArchive->close();
unlink($areasDocxPath);
check('PDF solo áreas: el título del encabezado identifica la vista', true,
    is_string($areasHeaderXml) && str_contains($areasHeaderXml, 'REPORTE MENSUAL DE DISPONIBILIDAD POR ÁREAS.')
    && ! str_contains($areasHeaderXml, 'REPORTE MENSUAL DE DISPONIBILIDAD DE INFRAESTRUCTURA TECNOLÓGICA.')
    && str_contains($areasHeaderXml, '<w:color w:val="26364A"/>')
    && str_contains($areasHeaderXml, 'Reporte por áreas'));
check('PDF solo áreas: período y disponibilidad general sin conteos de nodos', true,
    is_string($areasDocumentXml) && str_contains($areasDocumentXml, '${periodo}')
    && str_contains($areasDocumentXml, '${disponibilidadGeneral}')
    && ! str_contains($areasDocumentXml, '${etiquetaNodos}')
    && ! str_contains($areasDocumentXml, '${NodosDisponibles}')
    && ! str_contains($areasDocumentXml, '${NodosSinDatos}')
    && ! str_contains($areasDocumentXml, 'Reporte por áreas'));
$template->setHeaderScopeColor();
$template->setValues(['alcance' => MonthlyReportPdf::detailTitle($scoped([]))]);
$template->replaceWithCharts('GRAFICAS', $charts, true);
$docxPath = tempnam(sys_get_temp_dir(), 'sialu-chart-break-');
$template->saveAs($docxPath);
unset($template);
$docx = new ZipArchive;
$docx->open($docxPath);
$documentXml = $docx->getFromName('word/document.xml');
$generalHeaderXml = $docx->getFromName('word/header1.xml');
$docx->close();
unlink($docxPath);
check('PDF: la nota y la tabla empiezan en página nueva después de las gráficas', true,
    is_string($documentXml) && preg_match('/<w:pageBreakBefore\s*\/>.*?Nota: una celda/s', $documentXml) === 1);
check('PDF completo con gráficas: título azul marino solo bajo el mes', true,
    is_string($documentXml) && ! str_contains($documentXml, 'Reporte completo: áreas, grupos y nodos')
    && is_string($generalHeaderXml) && str_contains($generalHeaderXml, 'Reporte completo: áreas, grupos y nodos')
    && str_contains($generalHeaderXml, '<w:color w:val="26364A"/>'));
$plainTemplate = new MonthlyReportTemplate(__DIR__.'/../../resources/reports/Plantilla Reporte Mensual.docx');
$plainTemplate->setHeaderScopeColor();
$plainTemplate->setValues(['alcance' => 'Reporte completo: áreas, grupos y nodos']);
$plainTemplate->deleteParagraph('GRAFICAS');
$plainPath = tempnam(sys_get_temp_dir(), 'sialu-table-only-');
$plainTemplate->saveAs($plainPath);
unset($plainTemplate);
$plainArchive = new ZipArchive;
$plainArchive->open($plainPath);
$plainXml = $plainArchive->getFromName('word/document.xml');
$plainHeaderXml = $plainArchive->getFromName('word/header1.xml');
$plainArchive->close();
unlink($plainPath);
check('PDF sin gráficas: conserva el resumen y la tabla sin el marcador de gráficas', true,
    is_string($plainXml) && str_contains($plainXml, '${etiquetaNodos}')
    && str_contains($plainXml, '${periodo}') && str_contains($plainXml, '${disponibilidadGeneral}')
    && str_contains($plainXml, '${TABLA_REPORTE}') && ! str_contains($plainXml, '${GRAFICAS}')
    && ! str_contains($plainXml, 'Reporte completo: áreas, grupos y nodos')
    && is_string($plainHeaderXml) && str_contains($plainHeaderXml, 'Reporte completo: áreas, grupos y nodos'));
check('mini gráficas: escala indicada en los ejes, sin nota redundante', true,
    str_contains($charts[1]['svg'], '>60%</text>') && str_contains($charts[1]['svg'], '>100%</text>')
    && ! str_contains($charts[1]['svg'], 'Misma escala en todas las áreas'));
check('mini gráficas: nombre y porcentaje de cada grupo', true, str_contains($charts[1]['svg'], '>SITE<') && str_contains($charts[1]['svg'], '>50.000%<') && str_contains($charts[1]['svg'], '>Sin grupo<'));
$legendSeries = array_map(fn ($name) => ['name' => $name, 'monthly' => '99.000'],
    ['CCTV', 'CERT', 'DSI', 'CERT-Servers', 'DRT-TELEFONIA', 'DRT', 'Sin área']);
[$legendSvg] = (new ReflectionMethod(Charts::class, 'legend'))->invoke(null, $legendSeries, 0.0);
check('leyenda PDF: sin separador horizontal', 0,
    preg_match('/<line x1="0\.00" y1="[^"]+" x2="748\.80" y2="[^"]+" stroke="#c4cbd4" stroke-width="0\.60"\/>/', $legendSvg));
check('leyenda PDF: separadores grises entre columnas', 3,
    preg_match_all('/<line x1="([\d.]+)" y1="[^"]+" x2="\1" y2="[^"]+" stroke="#c4cbd4" stroke-width="0\.60"\/>/', $legendSvg));
$closeScale = Charts::scale(['92.311']);
$closePanel = (new ReflectionMethod(Charts::class, 'panel'))->invoke(null,
    ['area' => 'DRT Telefonia', 'disponibilidad' => '92.311'], [['grupo' => 'SITE', 'disponibilidad' => '92.311']],
    0, $closeScale, (Charts::WIDTH - 24) / 3);
check('mini gráficas: DRT Telefonía usa rosa', true, str_contains($closePanel['body'], '#C0267A'));
check('mini gráficas: las etiquetas cercanas del eje no se enciman', true,
    str_contains($closePanel['body'], '>91.5%</text>') && ! str_contains($closePanel['body'], '>92.0%</text>')
    && str_contains($closePanel['body'], '>100.0%</text>'));
check('SVG válido', [true, true], array_map(fn ($c) => simplexml_load_string($c['svg']) !== false, $charts));
check('nombre de archivo en enero', 'Estadisticas de los enlaces y nodos enero del 2027.pdf', MonthlyReportPdf::filename(array_merge($scopeReport, ['mes' => '2027-01'])));
$wrapped = Charts::wrap('Refrigeración_Campus I Norte Central', 40, 7.5);
check('etiquetas largas: se ajustan al ancho sin perder texto', [true, 'Refrigeración_CampusINorteCentral'],
    [max(array_map(fn ($l) => Charts::textWidth($l, 7.5), $wrapped)) <= 40, str_replace(' ', '', implode('', $wrapped))]);

if (in_array('--db', $argv, true) || in_array('--orion', $argv, true)) {
    $app = require __DIR__.'/../../bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
}
if (in_array('--orion', $argv, true)) {
    $runner = new MonthlyCalculationRunner(new MonthlyCalculationRepository);
    $data = $runner->collect('2026-10');
    $d153 = array_values(array_filter($data['dias'], fn ($d) => $d['node_id'] === 153));
    $r = B::build([['node_id' => 153, 'nombre' => null, 'area' => null, 'grupo' => null]], $d153, 31);
    check('Orion: límites UTC de 2026-10', ['2026-10-01 06:00:00.000', '2026-11-01 06:00:00.000', false], [$data['utc_inicio'], $data['utc_fin'], $data['provisional']]);
    check('Orion: 153 mensual', '66.315', $r['nodos'][0]['disponibilidad']);
    check('Orion: 153 día 21', '44.220', $r['nodos'][0]['caida_por_dia'][21]);
}
if (in_array('--db', $argv, true)) {
    $repo = new MonthlyCalculationRepository;
    $report = (new MonthlyReportService($repo))->report('2026-10');
    check('BD: 2026-10 cerrado', ['cerrado', false], [$report['estado_mes'], $report['provisional']]);
    check('BD: integridad (hash)', true, $report['calculo']['integridad_verificada'] ?? null);
    $node = array_values(array_filter($report['nodos'], fn ($x) => $x['node_id'] === 153))[0] ?? null;
    check('BD: 153 mensual', '66.315', $node['disponibilidad'] ?? null);
    check('BD: 153 día 1 / 20 / 21 / 22 / 31', ['0.000', '0.000', '44.220', '100.000', '100.000'],
        [$node['caida_por_dia'][1], $node['caida_por_dia'][20], $node['caida_por_dia'][21], $node['caida_por_dia'][22], $node['caida_por_dia'][31]]);
    // API JSON (what the screen renders) vs PDF rows: every node and summary cell, same text.
    $json = json_decode(json_encode($report), true);
    $pdfRows = MonthlyReportPdf::rows($report);
    $mismatch = 0;
    $byNode = array_column($json['nodos'], null, 'node_id');
    foreach ($pdfRows as $row) {
        if ($row['node_id'] === null) {
            continue;
        }
        $n = $byNode[$row['node_id']];
        $screen = array_map(fn ($v) => MonthlyReportPdf::dailyAvailability($v), array_values($n['caida_por_dia']));
        $screen[] = MonthlyReportPdf::tablePercent($n['disponibilidad']);
        $mismatch += array_slice($row['values'], 3) === $screen ? 0 : 1;
    }
    check('BD: PDF = API en todos los nodos', [0, count($json['nodos'])], [$mismatch, count(array_filter($pdfRows, fn ($r) => $r['node_id'] !== null))]);
    $row153 = array_values(array_filter($pdfRows, fn ($r) => $r['node_id'] === 153))[0];
    check('BD: PDF fila 153', ['', '55.7', '0.0', '66.315%'], [$row153['values'][3], $row153['values'][23], $row153['values'][24], end($row153['values'])]);
    check('BD: PDF disponibilidad general', MonthlyReportPdf::percent($json['resumen'][0]['disponibilidad'], 'Sin datos'), MonthlyReportPdf::fields($report)['disponibilidadGeneral']);
    // Summaries recomputed from the stored day sums.
    $stored = $repo->stored($report['calculo']['id']);
    $rebuilt = B::build(array_map(fn ($n) => ['node_id' => $n['node_id'], 'nombre' => $n['nombre'], 'area' => $n['area'], 'grupo' => $n['grupo']], $stored['nodos']), $stored['dias_crudos'], 31);
    check('BD: resúmenes recalculados', array_column($rebuilt['resumen'], 'disponibilidad'), array_column($stored['resumen'], 'disponibilidad'));
}

if (in_array('--render-pdf', $argv, true) || in_array('--render-group', $argv, true)
    || in_array('--render-complete', $argv, true) || in_array('--render-areas', $argv, true)
    || in_array('--render-area-scope', $argv, true)) {
    $app = require __DIR__.'/../../bootstrap/app.php';
    $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $variants = ['completo' => [true, MonthlyReportScope::general(), 'completa'],
        'completo-tabla' => [false, MonthlyReportScope::general(), 'completa'],
        'tabla' => [false, MonthlyReportScope::general(), 'areas'],
        'graficas' => [true, MonthlyReportScope::general(), 'areas'],
        'area-tabla' => [false, $area, 'completa'],
        'area-graficas' => [true, $area, 'completa'],
        'grupo' => [true, $scoped(['alcance' => 'grupo', 'area' => '["CCTV"]', 'grupo' => '["SITE"]']), 'completa']];
    $groupOf = fn (int $count) => [true, MonthlyReportScope::fromQuery(['alcance' => 'grupo', 'area' => '["CERT-Servers"]', 'grupo' => '["SITE"]'],
        manyNodesReport($count)), 'completa', manyNodesReport($count)];
    if (in_array('--render-group', $argv, true)) {
        $variants = ['grupo' => $variants['grupo'], 'grupo-14' => $groupOf(14), 'grupo-46' => $groupOf(46),
            'grupo-150' => $groupOf(150)];
    } elseif (in_array('--render-complete', $argv, true)) {
        $variants = ['completo' => $variants['completo'], 'completo-tabla' => $variants['completo-tabla']];
    } elseif (in_array('--render-areas', $argv, true)) {
        $variants = ['tabla' => $variants['tabla'], 'graficas' => $variants['graficas']];
    } elseif (in_array('--render-area-scope', $argv, true)) {
        $variants = ['area-tabla' => $variants['area-tabla'], 'area-graficas' => $variants['area-graficas']];
    }
    foreach ($variants as $name => $variant) {
        [$withCharts, $scope, $tableMode] = $variant;
        $pdf = MonthlyReportPdf::render($variant[3] ?? $scopeReport, $scope, $withCharts, $tableMode);
        check("PDF generado ({$name})", true, str_starts_with($pdf, '%PDF-'));
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR."sialu-mensual-{$name}-check.pdf";
        file_put_contents($path, $pdf);
        echo "PDF de revisión: {$path}\n";
    }
}

echo $failures === 0 ? "\nTodo correcto.\n" : "\n$failures fallo(s).\n";
exit($failures === 0 ? 0 : 1);
