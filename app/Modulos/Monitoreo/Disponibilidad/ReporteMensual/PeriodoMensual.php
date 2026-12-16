<?php

namespace App\Modulos\Monitoreo\Disponibilidad\ReporteMensual;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Calendar of the monthly report, without querying Orion. The exact UTC limits of a month are always taken from
 * Orion when it is calculated (TOUTC); here only the month on Orion's local clock is needed (which months exist, which
 * is current), using the UTC offset Orion reported at the latest calculation, or `sialu.orion.utc_offset_minutes`.
 */
final class PeriodoMensual
{
    public static function assertMonth(mixed $value): string
    {
        if (! is_string($value) || ! preg_match('/^(20\d{2})-(0[1-9]|1[0-2])$/', $value)) {
            throw new InvalidArgumentException('El mes debe tener el formato YYYY-MM.');
        }

        return $value;
    }

    /** First month the report covers (default 2025-12). */
    public static function firstMonth(): string
    {
        $value = (string) config('sialu.schedule.orion_monthly.first_month', '2025-12');

        return preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/', $value) ? $value : '2025-12';
    }

    public static function nextMonth(string $month): string
    {
        return CarbonImmutable::createFromFormat('!Y-m', $month, 'UTC')->addMonthNoOverflow()->format('Y-m');
    }

    public static function previousMonth(string $month): string
    {
        return CarbonImmutable::createFromFormat('!Y-m', $month, 'UTC')->subMonthNoOverflow()->format('Y-m');
    }

    public static function daysInMonth(string $month): int
    {
        return CarbonImmutable::createFromFormat('!Y-m', $month, 'UTC')->daysInMonth;
    }

    /** Orion's local time for a UTC instant, with the offset in minutes. */
    public static function local(CarbonImmutable $utc, int $offsetMinutes): CarbonImmutable
    {
        return $utc->utc()->addMinutes($offsetMinutes);
    }

    public static function currentMonth(CarbonImmutable $utc, int $offsetMinutes): string
    {
        return self::local($utc, $offsetMinutes)->format('Y-m');
    }

    /** @return list<string> months from $from to $to inclusive */
    public static function range(string $from, string $to): array
    {
        $months = [];
        for ($m = $from; $m <= $to; $m = self::nextMonth($m)) {
            $months[] = $m;
        }

        return $months;
    }
}
