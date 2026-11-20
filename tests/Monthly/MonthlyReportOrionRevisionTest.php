<?php

/**
 * Reproduces the NodeID 31 / 2026-10 discrepancy and checks the update policy (PHPUnit is not installed; plain PHP,
 * exits 1 on failure):
 *   capture 36 (evidence import, Orion answered 2026-11-18 17:45 UTC) → «Last Month» 95.719 %
 *   capture 40 (scheduled,       Orion answered 2026-11-20 18:09 UTC) → «Last Month» 95.269 %  (= «Disponibilidad de nodos»)
 * The current report is the most recent selection; a newer valid capture replaces it only after its values, averages,
 * report and PDF are checked, and earlier captures/selections stay for audit.
 *
 *   php tests/Monthly/MonthlyReportOrionRevisionTest.php        isolated (no database, no Orion)
 *   php tests/Monthly/MonthlyReportOrionRevisionTest.php --db   also checks the stored captures, read only
 */

use App\Integrations\Orion\OrionAvailabilityStatsParser as Parser;
use App\Services\Availability\Monthly\MonthlyCapturePlanner;
use App\Services\Availability\Monthly\MonthlyCaptureRepository;
use App\Services\Availability\Monthly\MonthlyReportBuilder;
use App\Services\Availability\Monthly\MonthlyReportPdf;
use App\Services\Availability\Monthly\MonthlyReportService;
use App\Services\Availability\Monthly\MonthlySelectionCheck as Check;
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

function answer(string $lastMonth): string
{
    $rows = [];
    foreach (Parser::PERIODS as $p) {
        $rows[] = [$p, $p === 'Last Month' ? $lastMonth : '100.000 %', $p];
    }

    return json_encode(['d' => ['__type' => 'System.Data.DataTable', 'Columns' => ['Period', 'Availability', 'NonLocalizedPeriod'], 'Rows' => $rows]]);
}

/** Captures 36 and 40 of 2026-10 as stored in production (three nodes). */
final class FakeRepository extends MonthlyCaptureRepository
{
    public array $captures = [];

    /** [node_id, area, grupo, Orion «Last Month» text, ConsultadoEn] */
    public array $nodes = [
        36 => [[4, 'CERT', 'CAMPUS I', '97.275 %', '2026-11-18 17:45:25.351'], [31, 'CCTV', 'CAMPUS I', '95.719 %', '2026-11-18 17:45:50.864'],
            [153, 'CERT', 'SITE', '23.719 %', '2026-11-18 17:48:50.995']],
        40 => [[4, 'CERT', 'CAMPUS I', '97.275 %', '2026-11-20 18:09:03.541'], [31, 'CCTV', 'CAMPUS I', '95.269 %', '2026-11-20 18:09:29.573'],
            [153, 'CERT', 'SITE', '11.983 %', '2026-11-20 18:12:41.509']],
    ];

    /** Selection history, oldest first; the current one is the LAST (migration 020). */
    public array $history = [[34, 36, null], [38, 40, 39]];

    public function __construct()
    {
        foreach ([36 => ['RESGUARDO', '2026-11-18 18:37:26.278'], 40 => ['PROGRAMADA', '2026-11-20 18:09:02.347']] as $id => [$origin, $start]) {
            $this->captures[$id] = (object) ['IdCaptura' => $id, 'Origen' => $origin, 'Estado' => 'COMPLETA', 'Valida' => 1, 'MesAnterior' => '2026-10',
                'MesActual' => '2026-11', 'FechaInicio' => $start, 'FechaFin' => $start, 'RelojOrionLocalInicio' => null, 'MotivosInvalidez' => null,
                'Advertencias' => null, 'SesionCerrada' => 1, 'HashContenido' => 'x', 'TotalNodos' => 3, 'NodosOk' => 3, 'NodosSinDatos' => 0,
                'NodosError' => 0, 'NodosNoConsultados' => 0];
        }
    }

    public function selection(string $month): ?array
    {
        [$sel, $capture, $previous] = end($this->history);

        return ['id_captura' => $capture, 'fecha' => '2026-11-20T18:41:24.864Z', 'id_seleccion' => $sel, 'id_captura_anterior' => $previous,
            'motivo' => 'Orion cambió «Last Month»', 'total' => count($this->history)];
    }

    public function find(int $id): ?object
    {
        return $this->captures[$id] ?? null;
    }

    public function verify(int $id): bool
    {
        return true;
    }

    public function consultedRange(int $id): array
    {
        $times = array_column($this->nodes[$id], 4);

        return ['desde' => self::iso(min($times)), 'hasta' => self::iso(max($times))];
    }

    /** movdDispCapturaNodo rows as the checks read them. */
    public function rows(int $id): array
    {
        return array_map(fn ($n) => ['NodoOrigen' => $n[0], 'Estado' => 'OK', 'RespuestaOrion' => answer($n[3]), 'TextoMesAnterior' => $n[3],
            'DispMesAnterior' => MonthlyReportBuilder::format(Parser::thousandths($n[3]))], $this->nodes[$id]);
    }

    public function labels(int $id): array
    {
        return array_map(fn ($n) => ['node_id' => $n[0], 'nombre' => 'N'.$n[0], 'area' => $n[1], 'grupo' => $n[2], 'estado' => 'OK'], $this->nodes[$id]);
    }

    public function stored(int $id, string $month): array
    {
        $nodes = array_map(fn ($n) => $n + ['motivo' => null, 'texto_orion' => null, 'milesimas' => null], $this->labels($id));
        foreach ($this->nodes[$id] as $i => $n) {
            $nodes[$i]['texto_orion'] = $n[3];
            $nodes[$i]['milesimas'] = Parser::thousandths($n[3]);
        }

        return ['nodos' => array_map(fn ($n) => $n + ['dias' => []], $nodes), 'resumen' => MonthlyReportBuilder::build($nodes, [], [])['resumen'], 'dias' => []];
    }
}

final class FakePlanner extends MonthlyCapturePlanner
{
    public function status(string $month, ?CarbonImmutable $now = null): array
    {
        return ['estado' => 'completo', 'ventana' => ['desde' => '2026-11-01T08:00:00Z', 'hasta' => '2026-12-01T06:00:00Z'],
            'intentos_fallidos' => 0, 'proximo_intento' => null, 'en_riesgo' => false, 'ultimo_intento' => null];
    }
}

$node = fn (array $r, int $id) => array_values(array_filter($r['nodos'], fn ($n) => $n['node_id'] === $id))[0];
$repo = new FakeRepository;
$service = new MonthlyReportService($repo, new FakePlanner($repo));
$now = CarbonImmutable::parse('2026-11-20 19:00:00', 'UTC');

// 1. Conversion is exact: two different numbers come from two different Orion texts.
check('texto 95.719 % → 95719 milésimas', 95719, Parser::thousandths('95.719 %'));
check('texto 95.269 % → 95269 milésimas', 95269, Parser::thousandths('95.269 %'));

// 2. The current report is the MOST RECENT selection (40), not the first (36).
$report = $service->report('2026-10', $now);
check('mes validado', 'validado', $report['estado_mes']);
check('captura vigente = última selección', 40, $report['captura']['id']);
check('NodeID 31 = «Last Month» actual de Orion', '95.269', $node($report, 31)['disponibilidad']);
check('NodeID 153', '11.983', $node($report, 153)['disponibilidad']);
check('NodeID 4 (no cambió)', '97.275', $node($report, 4)['disponibilidad']);
check('fecha de consulta de Orion', '2026-11-20T18:09:03.541Z', $report['captura']['consulta_orion']['desde']);
check('reemplaza a la captura 39', 39, $report['captura']['seleccion']['reemplaza_a']);
check('selecciones anteriores conservadas', 1, $report['captura']['seleccion']['selecciones_anteriores']);
check('general recalculado con los valores nuevos', MonthlyReportBuilder::format(MonthlyReportBuilder::average(97275 + 95269 + 11983, 3)), $report['resumen'][0]['disponibilidad']);

// 3. Checks before selecting capture 40.
[$problems, $expected] = Check::nodes($repo->rows(40));
check('nodos de la 40 = su respuesta «Last Month»', [], $problems);
check('valor esperado del NodeID 31', 95269, $expected[31]);
check('promedios de la 40 recalculados', [], Check::summaries($repo->labels(40), $expected, $repo->stored(40, '2026-10')['resumen']));
$preview = $service->preview('2026-10', 40, $now);
check('reporte y PDF de la 40', [], Check::report($preview, 40, $expected, MonthlyReportPdf::rows($preview), MonthlyReportPdf::fields($preview)));
check('PDF omite el detalle de la captura vigente', false, array_key_exists('vigencia', MonthlyReportPdf::fields($preview)));

// 4. The discrepancy is rejected wherever it could reappear.
$stale = $repo->rows(40);
$stale[1]['TextoMesAnterior'] = '95.719 %';
$stale[1]['DispMesAnterior'] = '95.719';
check('valor guardado distinto de la respuesta Orion → rechazado', 1, count(Check::nodes($stale)[0]));
$summary = $repo->stored(40, '2026-10')['resumen'];
$summary[0]['disponibilidad'] = '72.238'; // general of capture 36
check('promedio general viejo → rechazado', 1, count(Check::summaries($repo->labels(40), $expected, $summary)));
$old = $service->preview('2026-10', 36, $now);
check('reporte armado con la 36 → rechazado', 1, count(Check::report($old, 40, $expected, MonthlyReportPdf::rows($old), MonthlyReportPdf::fields($old))));
$rows = MonthlyReportPdf::rows($preview);
foreach ($rows as &$r) {
    if ($r['node_id'] === 31) {
        $r['values'][count($r['values']) - 1] = '95.719 %';
    }
}
unset($r);
check('PDF con el valor viejo del NodeID 31 → rechazado', ['PDF, nodo 31: muestra 95.719 % y el reporte 95.269 %.'], Check::report($preview, 40, $expected, $rows, MonthlyReportPdf::fields($preview)));

// 5. Optional: stored production captures, read only.
if (in_array('--db', $argv, true)) {
    $app = require __DIR__.'/../../bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $real = new MonthlyCaptureRepository;
    $db = $real->db();
    $text = fn (int $c, int $n) => $db->table('dbo.movdDispCapturaNodo')->where('IdCaptura', $c)->where('NodoOrigen', $n)->value('TextoMesAnterior');
    check('[db] captura 36 NodeID 31 conservada', '95.719 %', $text(36, 31));
    check('[db] captura 40 NodeID 31', '95.269 %', $text(40, 31));
    check('[db] selección vigente = la fila más reciente', (int) $db->table('dbo.movdDispSeleccionMes')->where('Mes', '2026-10')->orderByDesc('IdSeleccion')->value('IdCaptura'),
        $real->selection('2026-10')['id_captura']);
    check('[db] historial conserva la selección de la 36', true, in_array(36, array_column($real->selections('2026-10'), 'id_captura'), true));
    $r = (new MonthlyReportService($real))->report('2026-10');
    $pdf = [];
    foreach (MonthlyReportPdf::rows($r) as $row) {
        if ($row['node_id'] !== null) {
            $pdf[$row['node_id']] = end($row['values']);
        }
    }
    foreach ([31, 153, 111, 7, 4] as $n) {
        $answer = json_decode((string) $db->table('dbo.movdDispCapturaNodo')->where('IdCaptura', $r['captura']['id'])->where('NodoOrigen', $n)->value('RespuestaOrion'), true);
        $last = array_column(array_map(fn ($x) => [$x[2], $x[1]], $answer['d']['Rows']), 1, 0)['Last Month'];
        check("[db] NodeID $n: reporte y PDF = «Last Month» de su respuesta ($last)", [$last, $last], [$node($r, $n)['disponibilidad'].' %', $pdf[$n]]);
    }
    foreach ($db->table('dbo.movdDispCaptura')->where('MesAnterior', '2026-10')->where('Estado', 'COMPLETA')->pluck('IdCaptura') as $id) {
        [$p, $e] = Check::nodes($db->table('dbo.movdDispCapturaNodo')->where('IdCaptura', $id)->get(['NodoOrigen', 'Estado', 'RespuestaOrion', 'TextoMesAnterior', 'DispMesAnterior']));
        $labels = (new ReflectionMethod($real, 'builderNodes'))->invoke($real, (int) $id, 'anterior');
        check("[db] captura $id: nodos y promedios coherentes", [], array_merge($p, Check::summaries($labels, $e, $real->stored((int) $id, '2026-10')['resumen'])));
    }
}

echo $failures === 0 ? "\nTodas las comprobaciones pasaron.\n" : "\n$failures comprobaciones fallaron.\n";
exit($failures === 0 ? 0 : 1);
