<?php

namespace App\Modulos\Monitoreo\Disponibilidad\ReporteMensual\Comandos;

use App\Modulos\Integraciones\Ingesta\BaseDatosIngesta;
use App\Modulos\Monitoreo\Disponibilidad\ReporteMensual\CalculoMensualRepository;
use App\Modulos\Monitoreo\Disponibilidad\ReporteMensual\EjecutorCalculoMensual;
use App\Modulos\Monitoreo\Disponibilidad\ReporteMensual\PeriodoMensual;
use App\Modulos\Monitoreo\Disponibilidad\ReporteMensual\ReporteMensualService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

/**
 * Monthly availability calculations from Orion.ResponseTime (SWQL, read only in Orion).
 * --generate=YYYY-MM[,YYYY-MM…]: calculates those months now (closed month: whole month; current month: provisional).
 * --generate-from=YYYY-MM: calculates every month from that one to the current month, now.
 * --request=YYYY-MM: registers a calculation for the scheduler.
 * --process: (scheduler) closes abandoned calculations and runs the oldest pending one.
 * --ensure: (scheduler) requests the oldest closed month (from sialu.schedule.orion_monthly.first_month) that has no
 *   calculation of the whole month; the month just ended is requested from `start_at` (Orion local time) of day 1.
 *   After a failure the same month waits RETRY_MINUTES.
 * --ensure-current: (scheduler) one provisional calculation of the current month per Orion local day from `start_at`.
 * --status=YYYY-MM: the stored report of a month (without node rows), no writes.
 */
class CapturaMensualOrionCommand extends Command
{
    public const RETRY_MINUTES = 30;

    protected $signature = 'sialu:orion-monthly-capture
        {--generate= : Calcular ya uno o más meses (YYYY-MM, separados por coma)}
        {--generate-from= : Calcular ya todos los meses desde YYYY-MM hasta el mes actual}
        {--request= : Registrar un cálculo de un mes (YYYY-MM) para el programador}
        {--process : Ejecutar la solicitud pendiente más antigua}
        {--ensure : Solicitar el mes cerrado más antiguo sin cálculo del mes completo}
        {--ensure-current : Solicitar un cálculo provisional del mes actual una vez al día}
        {--status= : Reporte guardado de un mes (YYYY-MM), sin escrituras}';

    protected $description = 'Disponibilidad mensual desde Orion.ResponseTime (SWQL, solo lectura en Orion)';

    public function handle(): int
    {
        try {
            BaseDatosIngesta::verifyConfiguredConnection();
            $repository = new CalculoMensualRepository;
            $service = new ReporteMensualService($repository);
            if (($list = $this->option('generate')) !== null || ($from = $this->option('generate-from')) !== null) {
                $months = $list !== null ? array_map('trim', explode(',', (string) $list))
                    : PeriodoMensual::range(PeriodoMensual::assertMonth((string) $from), $service->currentMonth());

                return $this->generate($repository, $service, $months);
            }
            if (($month = $this->option('request')) !== null) {
                $service->assertAvailable((string) $month);
                $request = $repository->request($month, 'MANUAL', null);
                $this->info($request['creada'] ? "Cálculo {$request['id']} de $month registrado." : "Ya hay un cálculo de $month pendiente o en proceso: {$request['id']}.");

                return self::SUCCESS;
            }
            if ($this->option('process')) {
                $stale = $repository->failStale();
                if ($stale > 0) {
                    $this->warn("$stale cálculo(s) abandonado(s) cerrados como FALLIDA.");
                }
                $id = $repository->claim();
                if ($id === null) {
                    return self::SUCCESS;
                }
                $this->line("Cálculo $id en proceso.");
                $this->report($id, (new EjecutorCalculoMensual($repository))->run($id), $repository);

                return self::SUCCESS;
            }
            if ($this->option('ensure')) {
                $this->ensure($repository, $service, CarbonImmutable::now('UTC'));

                return self::SUCCESS;
            }
            if ($this->option('ensure-current')) {
                $this->ensureCurrent($repository, $service, CarbonImmutable::now('UTC'));

                return self::SUCCESS;
            }
            if (($month = $this->option('status')) !== null) {
                $report = $service->report(PeriodoMensual::assertMonth((string) $month));
                $nodes = count($report['nodos']);
                unset($report['nodos']);
                $this->line(json_encode($report + ['nodos' => $nodes], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

                return self::SUCCESS;
            }
            $this->error('Indique --generate, --generate-from, --request, --process, --ensure, --ensure-current o --status.');

            return self::INVALID;
        } catch (Throwable $e) {
            $this->error('No se completó el cálculo mensual: '.($e instanceof \RuntimeException || $e instanceof \InvalidArgumentException ? $e->getMessage() : class_basename($e)));

            return self::FAILURE;
        }
    }

    private function generate(CalculoMensualRepository $repository, ReporteMensualService $service, array $months): int
    {
        $failed = 0;
        foreach ($months as $month) {
            try {
                $service->assertAvailable($month);
            } catch (\InvalidArgumentException $e) {
                $this->error("$month: ".$e->getMessage());
                $failed++;

                continue;
            }
            $id = $repository->start($month, 'MANUAL');
            try {
                $this->report($id, (new EjecutorCalculoMensual($repository))->run($id), $repository);
            } catch (Throwable $e) {
                $this->error("$month: cálculo $id FALLIDA: ".($e instanceof \RuntimeException || $e instanceof \InvalidArgumentException ? $e->getMessage() : class_basename($e)));
                $failed++;
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** Quiet when there is nothing to do: it runs every 5 minutes. */
    private function ensure(CalculoMensualRepository $repository, ReporteMensualService $service, CarbonImmutable $now): void
    {
        if ($repository->hasOpen()) {
            return;
        }
        $offset = $service->offsetMinutes();
        $current = PeriodoMensual::currentMonth($now, $offset);
        $closed = $repository->currentByMonth(PeriodoMensual::range(PeriodoMensual::firstMonth(), $current));
        foreach (PeriodoMensual::range(PeriodoMensual::firstMonth(), PeriodoMensual::previousMonth($current)) as $month) {
            if (isset($closed[$month]) && ! (bool) $closed[$month]->Provisional) {
                continue;
            }
            // Give Orion `start_at` after local midnight to write the last records of the month just ended.
            [$h, $m] = array_map('intval', explode(':', ReporteMensualService::startAt()));
            $opens = CarbonImmutable::parse(PeriodoMensual::nextMonth($month).'-01 00:00:00', 'UTC')->subMinutes($offset)->addHours($h)->addMinutes($m);
            if ($now->lt($opens)) {
                return;
            }
            $last = $repository->lastFinished($month);
            if ($last !== null && $last->Estado === 'FALLIDA' && CarbonImmutable::parse($last->FechaFin, 'UTC')->addMinutes(self::RETRY_MINUTES)->gt($now)) {
                return;
            }
            $request = $repository->request($month, 'PROGRAMADA', null);
            if ($request['creada']) {
                $this->info("$month: cálculo del mes completo {$request['id']} solicitado.");
            }

            return;
        }
    }

    private function ensureCurrent(CalculoMensualRepository $repository, ReporteMensualService $service, CarbonImmutable $now): void
    {
        $offset = $service->offsetMinutes();
        $month = PeriodoMensual::currentMonth($now, $offset);
        if ($month < PeriodoMensual::firstMonth() || $repository->hasOpen()) {
            return;
        }
        $day = PeriodoMensual::local($now, $offset)->format('Y-m-d');
        $from = CarbonImmutable::parse($day.' 00:00:00', 'UTC')->subMinutes($offset);
        [$h, $m] = array_map('intval', explode(':', ReporteMensualService::startAt()));
        if ($now->lt($from->addHours($h)->addMinutes($m)) || $repository->requestedBetween($month, $from, $from->addDay()) !== []) {
            return;
        }
        $request = $repository->request($month, 'PROGRAMADA', null);
        if ($request['creada']) {
            $this->info("$month: cálculo provisional {$request['id']} solicitado para $day.");
        }
    }

    private function report(int $id, array $result, CalculoMensualRepository $repository): void
    {
        $c = $repository->find($id);
        $this->info("{$c->Mes}: cálculo $id {$result['estado']}".($result['provisional'] ? ' (provisional)' : ' (mes completo)')
            .", {$c->NodosConDatos}/{$c->TotalNodos} nodos con registros, hash {$result['hash']}.");
        foreach ($c->Advertencias === null ? [] : json_decode($c->Advertencias, true) as $warning) {
            $this->warn($warning);
        }
    }
}
