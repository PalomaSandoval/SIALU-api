<?php

namespace App\Modulos\Monitoreo\Disponibilidad\ReporteMensual;

use App\Http\Controllers\Controller;
use App\Modulos\Autenticacion\GestorSesion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use Throwable;

/**
 * Monthly availability report (disp-mensual-v2, source Orion.ResponseTime). The API never queries Orion: the
 * calculations are requested and run by the scheduler (or sialu:orion-monthly-capture) and every report or PDF is
 * rebuilt from stored calculations. Users see one report per month (GET /meses/{mes}).
 */
class ReporteMensualController extends Controller
{
    public function __construct(private ?CalculoMensualRepository $repository = null)
    {
        $this->repository ??= new CalculoMensualRepository;
    }

    private function service(): ReporteMensualService
    {
        return new ReporteMensualService($this->repository);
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
     * required for an area, group or node, which are validated against that same calculation (AlcanceReporteMensual).
     */
    public function pdf(Request $request, string $month, GestorSesion $session)
    {
        $userId = $session->userValue('IdUsuario');
        $limitKey = 'sialu-monthly-pdf:'.(string) $userId;
        $maxDownloads = (int) config('security.monthly_pdf.max_downloads', 6);
        $windowSeconds = (int) config('security.monthly_pdf.window_seconds', 300);
        if (RateLimiter::tooManyAttempts($limitKey, $maxDownloads)) {
            return response()->json(['message' => 'Demasiadas descargas de PDF. Intente nuevamente más tarde.'], 429)
                ->header('Retry-After', (string) RateLimiter::availableIn($limitKey));
        }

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
            $scope = AlcanceReporteMensual::fromQuery($request->query(), $report);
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
        $lock = Cache::lock('sialu-monthly-pdf-conversion', 240);
        if (! $lock->get()) {
            return response()->json(['message' => 'Ya se está generando un PDF. Intente nuevamente en un momento.'], 409);
        }

        try {
            RateLimiter::hit($limitKey, $windowSeconds);
            $pdf = PdfReporteMensual::render($report, $scope, $charts, $table);
        } catch (Throwable $e) {
            Log::warning('No fue posible generar el PDF de disponibilidad mensual.', ['exception' => $e]);

            return response()->json(['message' => 'No fue posible generar el PDF.'], 500);
        } finally {
            $lock->release();
        }

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.PdfReporteMensual::filename($report).'"',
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
}
