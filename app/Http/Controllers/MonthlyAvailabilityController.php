<?php

namespace App\Http\Controllers;

use App\Services\Availability\Monthly\MonthlyCalculationRepository;
use App\Services\Availability\Monthly\MonthlyReportPdf;
use App\Services\Availability\Monthly\MonthlyReportScope;
use App\Services\Availability\Monthly\MonthlyReportService;
use App\Services\SessionManager;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Monthly availability report (disp-mensual-v2, source Orion.ResponseTime). The API never queries Orion: requesting
 * a calculation only registers it (the scheduler runs it) and every report or PDF is rebuilt from stored calculations.
 * Users see one report per month (GET /meses/{mes}); calculations, their history and requests are administrative.
 */
class MonthlyAvailabilityController extends Controller
{
    /** Minimum minutes between manual requests for the same month. */
    public const REQUEST_INTERVAL_MINUTES = 5;

    public function __construct(private ?MonthlyCalculationRepository $repository = null)
    {
        $this->repository ??= new MonthlyCalculationRepository;
    }

    private function service(): MonthlyReportService
    {
        return new MonthlyReportService($this->repository);
    }

    /** POST /capturas {mes} (administrators): calculate (again) a month from Orion.ResponseTime. */
    public function request(Request $request, SessionManager $session)
    {
        try {
            $month = $this->service()->assertAvailable((string) $request->input('mes', ''));
        } catch (InvalidArgumentException $e) {
            return $this->invalid($e);
        }
        $last = $this->repository->lastManualRequest($month);
        if ($last !== null && $last->gt(CarbonImmutable::now('UTC')->subMinutes(self::REQUEST_INTERVAL_MINUTES))) {
            return response()->json(['message' => "Ya se solicitó un cálculo de $month hace menos de ".self::REQUEST_INTERVAL_MINUTES.' minutos.'], 429);
        }
        $userId = $session->userValue('IdUsuario');
        $result = $this->repository->request($month, 'MANUAL', is_numeric($userId) ? (int) $userId : null);
        if (! $result['creada']) {
            return response()->json(['message' => "Ya hay un cálculo de $month pendiente o en proceso.", 'data' => $this->status($result['id'])], 409);
        }

        return response()->json(['data' => $this->status($result['id'])], 202);
    }

    /** GET /capturas/{id} */
    public function show(string $id)
    {
        $calculation = ctype_digit($id) ? $this->status((int) $id) : null;

        return $calculation === null ? response()->json(['message' => 'El cálculo no existe.'], 404) : response()->json(['data' => $calculation]);
    }

    /** GET /capturas?mes=YYYY-MM (administrators): stored calculations, plus the legacy v1 captures kept for audit. */
    public function index(Request $request)
    {
        try {
            $month = $this->service()->assertAvailable((string) $request->query('mes', ''));
        } catch (InvalidArgumentException $e) {
            return $this->invalid($e);
        }

        return response()->json(['data' => [
            'mes' => $month,
            'calculos' => $this->service()->calculations($month),
            'en_curso' => $this->repository->openFor($month),
            'capturas_v1' => $this->repository->legacyCaptures($month),
        ]]);
    }

    /** GET /meses: months the report covers (first month … current month on Orion's clock) and their state. */
    public function months()
    {
        return response()->json(['data' => $this->service()->months()]);
    }

    /** GET /meses/{mes}: the single report of the month. */
    public function month(string $month)
    {
        try {
            return response()->json(['data' => $this->service()->report($month)]);
        } catch (InvalidArgumentException $e) {
            return $this->invalid($e);
        }
    }

    /**
     * GET /meses/{mes}/pdf[?calculo=id][&alcance=general|area|grupo|nodo&area=["…"]&grupo=["…"]&nodo=id][&graficas=0|1][&tabla=completa|areas|grupos]: rendered
     * only here, when the user downloads it. `calculo` is the calculation behind the report on screen; if the month's
     * report changed meanwhile the export is refused (409) so the PDF never differs from what the user saw. It is
     * required for an area, group or node, which are validated against that same calculation (MonthlyReportScope).
     */
    public function pdf(Request $request, string $month)
    {
        try {
            $report = $this->service()->report($month);
            $expected = $request->query('calculo', $request->query('captura'));
            if ($expected !== null && (! is_string($expected) || ! ctype_digit($expected))) {
                throw new InvalidArgumentException('El cálculo debe ser un número.');
            }
        } catch (InvalidArgumentException $e) {
            return $this->invalid($e);
        }
        if ($expected === null && $request->query('alcance', 'general') !== 'general') {
            return $this->invalid(new InvalidArgumentException('Falta el cálculo del reporte mostrado.'), 'calculo');
        }
        if ($report['calculo'] === null) {
            return response()->json(['message' => 'No disponible: todavía no hay un reporte de '.$report['mes'].'.'], 404);
        }
        if ($expected !== null && (int) $expected !== $report['calculo']['id']) {
            return response()->json(['message' => 'El reporte del mes se actualizó. Recarga la página y vuelve a exportar.'], 409);
        }
        if (! $report['calculo']['integridad_verificada']) {
            Log::error('El cálculo de disponibilidad mensual no coincide con su hash.', ['calculo' => $report['calculo']['id']]);

            return response()->json(['message' => 'El cálculo no coincide con su hash; no se genera el PDF.'], 409);
        }
        try {
            $scope = MonthlyReportScope::fromQuery($request->query(), $report);
        } catch (InvalidArgumentException $e) {
            return $this->invalid($e, 'alcance');
        }
        $charts = $request->query('graficas', '0');
        if (! in_array($charts, ['0', '1'], true)) {
            return $this->invalid(new InvalidArgumentException('El parámetro graficas debe ser 0 o 1.'), 'graficas');
        }
        $charts = $charts === '1';
        $table = $request->query('tabla', 'completa');
        if (! is_string($table) || ! in_array($table, ['completa', 'areas', 'grupos'], true)
            || ($table === 'areas' && $scope->type !== 'general') || ($table === 'grupos' && $scope->type !== 'area')) {
            return $this->invalid(new InvalidArgumentException('La tabla solicitada no corresponde a la vista del reporte.'), 'tabla');
        }
        try {
            $pdf = MonthlyReportPdf::render($report, $scope, $charts, $table);
        } catch (Throwable $e) {
            Log::warning('No fue posible generar el PDF de disponibilidad mensual.', ['exception' => $e]);

            return response()->json(['message' => 'No fue posible generar el PDF.'], 500);
        }

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.MonthlyReportPdf::filename($report).'"',
            'X-Alcance' => $scope->type,
            'Cache-Control' => 'no-store',
            'X-Calculo' => (string) $report['calculo']['id'],
            'X-Hash-Contenido' => (string) $report['calculo']['hash'],
        ]);
    }

    private function invalid(InvalidArgumentException $e, string $field = 'mes')
    {
        return response()->json(['message' => $e->getMessage(), 'errors' => [$field => [$e->getMessage()]]], 422);
    }

    private function status(int $id): ?array
    {
        $c = $this->repository->find($id);
        if ($c === null) {
            return null;
        }

        return [
            'id' => $id, 'mes' => $c->Mes, 'origen' => $c->Origen, 'estado' => strtolower($c->Estado), 'version' => $c->VersionCalculo,
            'provisional' => $c->Provisional === null ? null : (bool) $c->Provisional,
            'solicitada' => MonthlyCalculationRepository::iso($c->FechaSolicitud), 'inicio' => MonthlyCalculationRepository::iso($c->FechaInicio),
            'fin' => MonthlyCalculationRepository::iso($c->FechaFin), 'latido' => MonthlyCalculationRepository::iso($c->Latido),
            'utc_corte' => MonthlyCalculationRepository::iso($c->UtcCorte),
            'conteos' => $c->TotalNodos === null ? null : ['total' => (int) $c->TotalNodos, 'con_datos' => (int) $c->NodosConDatos, 'sin_datos' => (int) $c->NodosSinDatos],
            'mensaje_error' => $c->MensajeError, 'hash' => $c->HashContenido,
        ];
    }
}
