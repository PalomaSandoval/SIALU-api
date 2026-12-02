<?php

namespace App\Services\Availability\Monthly;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * The single report of one month, read only from stored calculations (never from Orion). The source of every
 * percentage is Orion.ResponseTime (see MonthlyReportBuilder); the calculation behind the report is chosen by
 * MonthlyCalculationRepository::current():
 *
 * estado_mes:
 * - cerrado: a calculation of the whole calendar month;
 * - provisional: only a calculation up to a cut inside the month (always the case for the current month);
 * - sin_calculo: no completed calculation yet (`solicitud` says whether one is pending or in progress).
 */
class MonthlyReportService
{
    public function __construct(private MonthlyCalculationRepository $repository) {}

    public static function startAt(): string
    {
        $value = (string) config('sialu.schedule.orion_monthly.start_at', '02:00');

        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) ? $value : '02:00';
    }

    /** UTC offset of Orion's local time: as measured at the latest calculation, else configured. */
    public function offsetMinutes(): int
    {
        return $this->repository->orionOffsetMinutes() ?? (int) config('sialu.orion.utc_offset_minutes', -360);
    }

    public function currentMonth(?CarbonImmutable $now = null): string
    {
        return MonthlyPeriod::currentMonth($now ?? CarbonImmutable::now('UTC'), $this->offsetMinutes());
    }

    /** @throws InvalidArgumentException outside first month … current month */
    public function assertAvailable(string $month, ?CarbonImmutable $now = null): string
    {
        MonthlyPeriod::assertMonth($month);
        if ($month > $this->currentMonth($now)) {
            throw new InvalidArgumentException('El mes todavía no comienza.');
        }
        if ($month < MonthlyPeriod::firstMonth()) {
            throw new InvalidArgumentException('El reporte está disponible desde '.MonthlyPeriod::firstMonth().'.');
        }

        return $month;
    }

    /** Months the report covers, with the state of each. */
    public function months(?CarbonImmutable $now = null): array
    {
        $current = $this->currentMonth($now);
        $months = MonthlyPeriod::range(MonthlyPeriod::firstMonth(), $current);
        $byMonth = $this->repository->currentByMonth($months);

        return ['primer_mes' => MonthlyPeriod::firstMonth(), 'mes_actual' => $current, 'meses' => array_map(fn ($m) => [
            'mes' => $m,
            'estado_mes' => ! isset($byMonth[$m]) ? 'sin_calculo' : ((bool) $byMonth[$m]->Provisional ? 'provisional' : 'cerrado'),
            'calculo' => isset($byMonth[$m]) ? (int) $byMonth[$m]->IdCalculo : null,
        ], array_reverse($months))];
    }

    public function report(string $month, ?CarbonImmutable $now = null): array
    {
        $this->assertAvailable($month, $now);
        $calculation = $this->repository->current($month);

        return $calculation === null ? $this->unavailable($month, $now) : $this->build($calculation, $now);
    }

    private function base(string $month, ?CarbonImmutable $now): array
    {
        $open = $this->repository->openFor($month);
        $request = $open === null ? null : $this->repository->find($open);
        $last = $this->repository->lastFinished($month);

        return [
            'mes' => $month, 'dias_mes' => MonthlyPeriod::daysInMonth($month), 'mes_en_curso' => $month === $this->currentMonth($now),
            'version' => MonthlyReportBuilder::VERSION, 'fuente' => MonthlyReportBuilder::SOURCE,
            'solicitud' => $request === null ? null : ['estado' => strtolower($request->Estado), 'solicitada' => MonthlyCalculationRepository::iso($request->FechaSolicitud)],
            'ultimo_fallo' => $last !== null && $last->Estado === 'FALLIDA'
                ? ['fin' => MonthlyCalculationRepository::iso($last->FechaFin), 'motivo' => $last->MensajeError] : null,
        ];
    }

    private function unavailable(string $month, ?CarbonImmutable $now): array
    {
        return $this->base($month, $now) + ['estado_mes' => 'sin_calculo', 'provisional' => false, 'calculo' => null, 'dias' => [], 'resumen' => [], 'nodos' => []];
    }

    private function build(object $c, ?CarbonImmutable $now): array
    {
        $id = (int) $c->IdCalculo;
        $month = (string) $c->Mes;
        $stored = $this->repository->stored($id);
        $provisional = (bool) $c->Provisional;
        $localCut = CarbonImmutable::parse($c->LocalCorte, 'UTC');
        $days = [];
        for ($day = 1; $day <= MonthlyPeriod::daysInMonth($month); $day++) {
            $start = CarbonImmutable::parse(sprintf('%s-%02d 00:00:00', $month, $day), 'UTC');
            $days[] = ['dia' => $day, 'estado' => match (true) {
                $start->addDay()->lte($localCut) => 'completo',
                $start->lt($localCut) => 'en_curso',
                default => 'futuro',
            }];
        }
        $local = fn ($v) => $v === null ? null : CarbonImmutable::parse($v, 'UTC')->format('Y-m-d H:i:s');
        $strip = fn (array $row) => array_diff_key($row, ['suma' => 0]);

        return $this->base($month, $now) + [
            'estado_mes' => $provisional ? 'provisional' : 'cerrado', 'provisional' => $provisional,
            'calculo' => [
                'id' => $id, 'origen' => $c->Origen, 'estado' => $c->Estado, 'version' => $c->VersionCalculo,
                'inicio' => MonthlyCalculationRepository::iso($c->FechaInicio), 'fin' => MonthlyCalculationRepository::iso($c->FechaFin),
                // Limits in Orion local time [desde, hasta) and the UTC instants used to filter ObservationTimestamp.
                'periodo' => [
                    'local_desde' => $local($c->LocalInicio), 'local_hasta' => $local($c->LocalCorte), 'local_fin_mes' => $local($c->LocalFin),
                    'utc_desde' => MonthlyCalculationRepository::iso($c->UtcInicio), 'utc_hasta' => MonthlyCalculationRepository::iso($c->UtcCorte),
                    'utc_fin_mes' => MonthlyCalculationRepository::iso($c->UtcFin),
                ],
                'reloj_orion' => ['utc' => MonthlyCalculationRepository::iso($c->RelojOrionUtc), 'local' => $local($c->RelojOrionLocal)],
                'conteos' => ['total' => (int) $c->TotalNodos, 'con_datos' => (int) $c->NodosConDatos, 'sin_datos' => (int) $c->NodosSinDatos],
                'registros' => (int) $c->Registros,
                'advertencias' => $c->Advertencias === null ? [] : json_decode($c->Advertencias, true),
                'hash' => $c->HashContenido, 'integridad_verificada' => $this->repository->verify($id),
            ],
            'dias' => $days,
            'resumen' => array_map($strip, $stored['resumen']),
            'nodos' => array_map(fn ($n) => $strip(['estado' => strtolower($n['estado'])] + $n), $stored['nodos']),
        ];
    }

    /** Calculations of a month, for administrators. */
    public function calculations(string $month): array
    {
        return array_map(fn ($c) => [
            'id' => (int) $c->IdCalculo, 'origen' => $c->Origen, 'estado' => $c->Estado, 'version' => $c->VersionCalculo,
            'provisional' => $c->Provisional === null ? null : (bool) $c->Provisional,
            'solicitada' => MonthlyCalculationRepository::iso($c->FechaSolicitud), 'inicio' => MonthlyCalculationRepository::iso($c->FechaInicio),
            'fin' => MonthlyCalculationRepository::iso($c->FechaFin), 'utc_corte' => MonthlyCalculationRepository::iso($c->UtcCorte),
            'mensaje_error' => $c->MensajeError, 'hash' => $c->HashContenido,
        ], $this->repository->forMonth($month));
    }
}
