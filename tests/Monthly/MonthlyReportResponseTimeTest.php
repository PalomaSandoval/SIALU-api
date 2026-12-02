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
$area = $scoped(['alcance' => 'area', 'area' => '["CCTV"]']);
check('alcance área: resumen del área, sus grupos y nodos', ['AREA:CCTV/', 'GRUPO:CCTV/SITE', 1, 2, 'GRUPO:CCTV/Sin grupo', 3], $names($area));
check('alcance área: conteos del área', ['total' => 3, 'con_datos' => 1, 'sin_datos' => 2], $area->counts());
check('alcance área: etiquetas y cifra del área', ['Nodos del área', '3', 'DISPONIBILIDAD DEL ÁREA', MonthlyReportPdf::percent($area->area['disponibilidad'], 'Sin datos')],
    array_map(fn ($k) => MonthlyReportPdf::fields($scopeReport, $area)[$k], ['etiquetaNodos', 'NumeroNodos', 'etiquetaDisponibilidad', 'disponibilidadGeneral']));
check('alcance general: cifras y etiquetas globales sin cambio', ['Nodos Totales', '5', '2', 'DISPONIBILIDAD GENERAL', ''],
    array_map(fn ($k) => MonthlyReportPdf::fields($scopeReport)[$k], ['etiquetaNodos', 'NumeroNodos', 'NodosDisponibles', 'etiquetaDisponibilidad', 'alcance']));
check('alcance grupo nulo («Sin grupo») distinto del texto', [3], array_values(array_filter($names($scoped(['alcance' => 'grupo', 'area' => '["CCTV"]', 'grupo' => '[null]'])), 'is_int')));
check('área nula vs área llamada «Sin área»', [[5], [4]], [array_values(array_filter($names($scoped(['alcance' => 'area', 'area' => '[null]'])), 'is_int')),
    array_values(array_filter($names($scoped(['alcance' => 'area', 'area' => '["Sin área"]'])), 'is_int'))]);
$node = $scoped(['alcance' => 'nodo', 'area' => '["CCTV"]', 'grupo' => '["SITE"]', 'nodo' => '2']);
check('alcance nodo: área y grupo como contexto + nodo', ['AREA:CCTV/', 'GRUPO:CCTV/SITE', 2], $names($node));
check('alcance nodo: conteos y cifra del nodo', [['total' => 1, 'con_datos' => 0, 'sin_datos' => 1], 'Sin datos', 'DISPONIBILIDAD DEL NODO'],
    [$node->counts(), MonthlyReportPdf::fields($scopeReport, $node)['disponibilidadGeneral'], MonthlyReportPdf::fields($scopeReport, $node)['etiquetaDisponibilidad']]);
check('alcance: descripción y nombre de archivo', ['Área: CCTV · Grupo: SITE · Nodo: A2 (#2)', 'disponibilidad-orion-2026-11-nodo-2.pdf',
    'disponibilidad-orion-2026-11-grupo-sin-area-site.pdf', 'disponibilidad-orion-2026-11.pdf'],
    [$node->description(), MonthlyReportPdf::filename($scopeReport, $node), MonthlyReportPdf::filename($scopeReport, $scoped(['alcance' => 'grupo', 'area' => '["Sin área"]', 'grupo' => '["SITE"]'])),
        MonthlyReportPdf::filename($scopeReport, MonthlyReportScope::general())]);
check('alcance: nombre de archivo sin caracteres problemáticos', 1, preg_match('/^[a-z0-9.-]+$/', MonthlyReportPdf::filename($scopeReport, MonthlyReportScope::fromQuery(['alcance' => 'area', 'area' => '["Sin área"]'], $scopeReport))));
check('alcance: rechazos', array_fill(0, 10, true), array_map($rejects, [
    ['alcance' => 'todo'], ['alcance' => 'area'], ['alcance' => 'area', 'area' => 'CCTV'], ['alcance' => 'area', 'area' => '["NOEXISTE"]'],
    ['alcance' => 'grupo', 'area' => '["CCTV"]', 'grupo' => '["NOEXISTE"]'], ['alcance' => 'grupo', 'area' => '[null]', 'grupo' => '[null]'],
    ['alcance' => 'nodo', 'area' => '["CCTV"]', 'grupo' => '["SITE"]', 'nodo' => '3'], ['alcance' => 'nodo', 'area' => '["CCTV"]', 'grupo' => '["SITE"]', 'nodo' => '-1'],
    ['area' => '["CCTV"]'], ['alcance' => 'area', 'area' => '["CCTV"]', 'nodo' => '1'],
]));

// 8. PDF charts: same series, values and scale as the page; nothing recalculated.
check('escala: igual que la página (55.78 → 50–100)', [50.0, 100.0, true], [Charts::scale(['55.780'])['lower'], end(Charts::scale(['55.780'])['ticks']), Charts::scale(['55.780'])['zoomed']]);
check('escala: 92.311 → 90–100 de 2 en 2', [90.0, 92.0, 94.0, 96.0, 98.0, 100.0], Charts::scale(['92.311', '100.000'])['ticks']);
check('escala: cerca de 0% o sin datos → 0–100', [false, false], [Charts::scale(['3.000'])['zoomed'], Charts::scale([])['zoomed']]);
$all100 = Charts::scale(['100.000']);
check('escala: todo en 100% → ampliada bajo 100', true, $all100['lower'] > 99 && $all100['lower'] < 100 && end($all100['ticks']) === 100.0);
$scopeReport['dias'] = array_map(fn ($d) => ['dia' => $d, 'estado' => 'completo'], range(1, 30));
[$title, $series] = Charts::lineSeries($scopeReport, MonthlyReportScope::general());
check('gráfica general: una serie por área, en orden', ['Disponibilidad diaria por área', ['CCTV', 'Sin área', 'Sin área']],
    [$title, array_column($series, 'name')]);
[, $series] = Charts::lineSeries($scopeReport, $area);
check('gráfica de área: una serie por grupo, valor diario = 100 − caída', [['SITE', 'Sin grupo'], '50.000', null, $area->area['disponibilidad']],
    [array_column($series, 'name'), $series[0]['days'][1], $series[1]['days'][1], $scoped(['alcance' => 'area', 'area' => '["CCTV"]'])->area['disponibilidad']]);
[$title, $series] = Charts::lineSeries($scopeReport, $node);
check('gráfica de nodo: una serie, mensual guardado', ['Disponibilidad diaria de CCTV › SITE › A2', ['A2 (#2)'], [null]], [$title, array_column($series, 'name'), array_column($series, 'monthly')]);
$charts = Charts::build($scopeReport, $node);
check('gráfica sin datos: lo indica', [1, true], [count($charts), str_contains($charts[0]['svg'], 'Sin datos: ninguna serie tiene registros')]);
$charts = Charts::build($scopeReport, MonthlyReportScope::general());
check('general: líneas + una fila de mini gráficas por cada tres áreas (incluida «Sin área» nula)', 2, count($charts));
check('mini gráficas: escala indicada en los ejes, sin nota redundante', true,
    str_contains($charts[1]['svg'], '>60%</text>') && str_contains($charts[1]['svg'], '>100%</text>')
    && ! str_contains($charts[1]['svg'], 'Misma escala en todas las áreas'));
check('mini gráficas: nombre y porcentaje de cada grupo', true, str_contains($charts[1]['svg'], '>SITE<') && str_contains($charts[1]['svg'], '>50.000%<') && str_contains($charts[1]['svg'], '>Sin grupo<'));
check('SVG válido', [true, true], array_map(fn ($c) => simplexml_load_string($c['svg']) !== false, $charts));
check('nombre de archivo con gráficas', 'disponibilidad-orion-2026-11-nodo-2-graficas.pdf', MonthlyReportPdf::filename($scopeReport, $node, true));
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

echo $failures === 0 ? "\nTodo correcto.\n" : "\n$failures fallo(s).\n";
exit($failures === 0 ? 0 : 1);
