<?php

namespace App\Services\Availability\Monthly;

/**
 * Static, print-ready charts (SVG, sizes in points) of a stored monthly report, for the PDF. They follow the
 * report page (OrionMonthlyExplorer / MonthlyAvailabilityChart):
 * - the same series per level: areas (general), the groups of an area, the nodes of a group, or one node;
 * - daily value = 100 − stored `caida_por_dia` (exactly the complement the table prints), monthly value = stored
 *   `disponibilidad`; nothing is averaged or recalculated;
 * - the same colors and dashes by series index, a day without data breaks the line (never 0 %);
 * - the same vertical scale: zoomed from a round value under the lowest value up to 100 %, or 0–100 %.
 * For the whole report there is also a grid of small horizontal-bar charts (one per area, monthly value of its
 * groups) on one common, explicit scale.
 */
final class MonthlyReportCharts
{
    /** Width of the page's text area: 14976 twips. */
    public const WIDTH = 748.8;

    /** MonthlyAvailabilityChart.tsx: fixed categorical order, then the dash changes every eight series. */
    private const COLORS = ['#235fbd', '#bd4a27', '#793bb2', '#087c80', '#ad356a', '#8b6500', '#b62d3b', '#347845'];

    private const DASHES = [null, '5 3', '1.4 2.2'];

    private const STEPS = [0.01, 0.02, 0.05, 0.1, 0.2, 0.25, 0.5, 1, 2, 2.5, 5, 10, 20, 25];

    private const MONTHS = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

    private const TEXT = '#1f2933';

    private const MUTED = '#5f6b7a';

    private const AXIS = '#9aa4b1';

    private const GRID = '#e1e5ea';

    private const FONT = 'Arial';

    /** Line height of chart text, as a multiple of the font size. */
    private const LEADING = 1.25;

    /**
     * Every chart of the scope, in order.
     *
     * @return list<array{svg: string, width: float, height: float}>
     */
    public static function build(array $report, MonthlyReportScope $scope): array
    {
        [$title, $series] = self::lineSeries($report, $scope);
        $charts = [self::lineChart($report, $title, $series)];
        if ($scope->type === 'general') {
            array_push($charts, ...self::groupBars($report));
        }

        return $charts;
    }

    /**
     * Title and series of the line chart, as the report page builds them for the same selection.
     *
     * @return array{0: string, 1: list<array{name: string, monthly: ?string, days: array<int, ?string>}>}
     */
    public static function lineSeries(array $report, MonthlyReportScope $scope): array
    {
        $area = $scope->area === null ? null : self::areaName($scope->area['area']);
        $group = $scope->group === null ? null : self::groupName($scope->group['grupo']);
        $summary = fn (array $s, string $name) => ['name' => $name, 'monthly' => $s['disponibilidad'], 'days' => self::days($report, $s)];
        $node = fn (array $n) => ['name' => ($n['nombre'] ?? 'Nodo sin nombre').' (#'.$n['node_id'].')', 'monthly' => $n['disponibilidad'], 'days' => self::days($report, $n)];

        return match ($scope->type) {
            'general' => ['Disponibilidad diaria por área', array_values(array_map(fn ($s) => $summary($s, self::areaName($s['area'])),
                array_filter($report['resumen'], fn ($s) => $s['nivel'] === 'AREA')))],
            'area' => ["Disponibilidad diaria de los grupos de $area", array_values(array_map(fn ($s) => $summary($s, self::groupName($s['grupo'])),
                array_filter($report['resumen'], fn ($s) => $s['nivel'] === 'GRUPO' && $s['area'] === $scope->area['area'])))],
            'grupo' => ["Disponibilidad diaria de los nodos de $area › $group", array_values(array_map($node,
                array_filter($report['nodos'], fn ($n) => $n['area'] === $scope->area['area'] && $n['grupo'] === $scope->group['grupo'])))],
            'nodo' => ["Disponibilidad diaria de $area › $group › ".($scope->node['nombre'] ?? 'Nodo #'.$scope->node['node_id']), [$node($scope->node)]],
        };
    }

    /**
     * Vertical scale, as zoomedScale() of monthlyExplorer.ts: from a round value a little under the lowest value up
     * to 100 %, or the full 0–100 % when there is no data or the lowest value is near 0 %.
     *
     * @param  list<string>  $values  percentages as stored ("99.981")
     * @return array{lower: float, ticks: list<float>, decimals: int, zoomed: bool}
     */
    public static function scale(array $values): array
    {
        $full = ['lower' => 0.0, 'ticks' => [0.0, 25.0, 50.0, 75.0, 100.0], 'decimals' => 0, 'zoomed' => false];
        if ($values === []) {
            return $full;
        }
        $lowest = min(array_map('floatval', $values));
        $span = max(100 - $lowest, 1);
        $raw = $lowest - max($span * 0.1, 0.1);
        $step = 25;
        foreach (self::STEPS as $candidate) {
            if ((100 - $raw) / $candidate <= 6) {
                $step = $candidate;
                break;
            }
        }
        $round = fn (float $n) => round($n * 1000) / 1000;
        $lower = $round(floor($round($raw / $step)) * $step);
        if ($lower <= 0) {
            return $full;
        }
        $ticks = [];
        for ($k = 0; $round($lower + $k * $step) <= 100; $k++) {
            $ticks[] = $round($lower + $k * $step);
        }
        $decimals = strlen(explode('.', rtrim(rtrim(sprintf('%.3F', $step), '0'), '.').'.')[1]);

        return ['lower' => $lower, 'ticks' => $ticks, 'decimals' => $decimals, 'zoomed' => true];
    }

    /** Daily availability of a row: 100 − stored drop, as the three-decimal text; null = no data. */
    private static function days(array $report, array $row): array
    {
        $days = [];
        for ($day = 1; $day <= (int) $report['dias_mes']; $day++) {
            $drop = $row['caida_por_dia'][$day] ?? $row['caida_por_dia'][(string) $day] ?? null;
            $days[$day] = $drop === null ? null : bcsub('100.000', (string) $drop, 3);
        }

        return $days;
    }

    /** @param list<array{name: string, monthly: ?string, days: array<int, ?string>}> $series */
    private static function lineChart(array $report, string $title, array $series): array
    {
        $w = self::WIDTH;
        $days = (int) $report['dias_mes'];
        $states = [];
        foreach ($report['dias'] as $d) {
            $states[(int) $d['dia']] = $d['estado'];
        }
        $values = [];
        foreach ($series as $s) {
            foreach ($s['days'] as $v) {
                if ($v !== null) {
                    $values[] = $v;
                }
            }
        }
        $scale = self::scale($values);
        $lower = $scale['lower'];
        $top = 100 + (100 - $lower) * 0.05;
        $month = self::MONTHS[(int) substr($report['mes'], 5, 2) - 1];
        $out = [];

        $y = 0.0;
        $out[] = self::text(0, $y + 12, $title, 11.5, ['weight' => 'bold']);
        $out[] = self::text(0, $y + 25, ucfirst($month).' '.substr($report['mes'], 0, 4)
            .($report['provisional'] ? ' (provisional)' : ''), 8, ['fill' => self::MUTED]);

        $left = 46.0;
        $right = $w - 6;
        $plotTop = $y + 44;
        $plotH = 165.0;
        $bottom = $plotTop + $plotH;
        $px = fn (float $day) => $left + ($day - 0.5) / $days * ($right - $left);
        $py = fn (float $v) => $plotTop + ($top - $v) / ($top - $lower) * $plotH;

        // Days that have not happened yet and the day in progress, as on the page.
        $future = array_keys(array_filter($states, fn ($s) => $s === 'futuro'));
        if ($future !== []) {
            $x1 = $px(min($future) - 0.5);
            $out[] = self::rect($x1, $plotTop, $px(max($future) + 0.5) - $x1, $plotH, '#eef1f4');
            if (count($future) > 3) {
                $out[] = self::text(($x1 + $px(max($future) + 0.5)) / 2, $plotTop - 3, 'Aún no transcurre', 7, ['fill' => self::MUTED, 'anchor' => 'middle']);
            }
        }
        $current = array_search('en_curso', $states, true);
        if ($current !== false) {
            $out[] = self::rect($px($current - 0.5), $plotTop, $px($current + 0.5) - $px($current - 0.5), $plotH, '#fff1c7');
            $out[] = self::text($px($current), $plotTop - 3, 'En curso', 7, ['fill' => '#6b5400', 'anchor' => 'middle', 'weight' => 'bold']);
        }

        foreach ($scale['ticks'] as $tick) {
            $ty = $py($tick);
            $out[] = self::line($left, $ty, $right, $ty, self::GRID, 0.6);
            $out[] = self::text($left - 8, $ty + 2.6, self::pct($tick, $scale['decimals']), 7.5, ['fill' => self::MUTED, 'anchor' => 'end']);
        }
        $out[] = self::line($left, $plotTop, $left, $bottom, self::AXIS, 0.8);
        $out[] = self::line($left, $bottom, $right, $bottom, self::AXIS, 0.8);
        if ($scale['zoomed']) {
            $out[] = self::axisBreak($left, $bottom - 6);
        }
        for ($day = 1; $day <= $days; $day++) {
            $out[] = self::line($px($day), $bottom, $px($day), $bottom + 3, self::AXIS, 0.6);
            $out[] = self::text($px($day), $bottom + 11, (string) $day, 7.5, ['fill' => self::MUTED, 'anchor' => 'middle']);
        }
        $out[] = self::text(($left + $right) / 2, $bottom + 23, 'Día de '.$month, 8, ['fill' => self::MUTED, 'anchor' => 'middle']);
        $out[] = self::text(0, 0, 'Disponibilidad (%)', 8, ['fill' => self::MUTED, 'anchor' => 'middle',
            'transform' => sprintf('translate(9 %.2F) rotate(-90)', $plotTop + $plotH / 2)]);

        $hasGap = false;
        $isolated = false;
        // Highest monthly value first, so the lines with less availability are drawn on top of the ones at 100 %.
        $drawOrder = array_keys($series);
        usort($drawOrder, fn ($a, $b) => (($series[$b]['monthly'] === null) <=> ($series[$a]['monthly'] === null))
            ?: bccomp((string) ($series[$b]['monthly'] ?? '0'), (string) ($series[$a]['monthly'] ?? '0'), 3) ?: $a <=> $b);
        foreach ($drawOrder as $index) {
            $s = $series[$index];
            $segment = [];
            $flush = function () use (&$segment, &$out, &$isolated, $index) {
                if (count($segment) === 1) {
                    [$x, $yy] = $segment[0];
                    $out[] = sprintf('<circle cx="%.2F" cy="%.2F" r="1.9" fill="%s"/>', $x, $yy, self::color($index));
                    $isolated = true;
                } elseif (count($segment) > 1) {
                    $out[] = sprintf('<polyline points="%s" fill="none" stroke="%s" stroke-width="1.3" stroke-linejoin="round" stroke-linecap="round"%s/>',
                        implode(' ', array_map(fn ($p) => sprintf('%.2F,%.2F', $p[0], $p[1]), $segment)), self::color($index),
                        self::dash($index) === null ? '' : ' stroke-dasharray="'.self::dash($index).'"');
                }
                $segment = [];
            };
            $seen = false;
            $gapOpen = false;
            foreach ($s['days'] as $day => $v) {
                if ($v === null) {
                    $flush();
                    $gapOpen = $seen && ($states[$day] ?? 'completo') !== 'futuro';
                    continue;
                }
                $hasGap = $hasGap || $gapOpen;
                $seen = true;
                $gapOpen = false;
                $segment[] = [$px($day), $py((float) $v)];
            }
            $flush();
        }
        if ($values === []) {
            $out[] = self::rect(($left + $right) / 2 - 170, $plotTop + $plotH / 2 - 16, 340, 28, '#ffffff', '#c4cbd4');
            $out[] = self::text(($left + $right) / 2, $plotTop + $plotH / 2 + 2, 'Sin datos: ninguna serie tiene registros en el periodo', 9,
                ['anchor' => 'middle', 'weight' => 'bold', 'fill' => self::MUTED]);
        }

        $y = $bottom + 38;
        [$legend, $y] = self::legend($series, $y);
        $out[] = $legend;

        $notes = [];
        if ($hasGap) {
            $notes[] = 'Línea interrumpida: día sin datos (no equivale a 0%).';
        }
        if ($isolated) {
            $notes[] = 'Punto aislado: día con datos entre días sin datos.';
        }
        if ($current !== false) {
            $notes[] = 'Día en curso: valor parcial.';
        }
        if ($future !== []) {
            $notes[] = 'Zona gris: días que aún no transcurren.';
        }
        $notes[] = 'Valores diarios y mensuales tomados del cálculo guardado; la tabla contiene los mismos valores.';
        $out[] = self::text(0, $y + 8, implode('  ', $notes), 7, ['fill' => self::MUTED]);

        return self::svg($w, $y + 12, implode('', $out));
    }

    /** Ranked like the page: lowest monthly availability first, series without data last. */
    private static function legend(array $series, float $y): array
    {
        $w = self::WIDTH;
        $order = array_keys($series);
        usort($order, fn ($a, $b) => (($series[$a]['monthly'] === null) <=> ($series[$b]['monthly'] === null))
            ?: bccomp((string) ($series[$a]['monthly'] ?? '0'), (string) ($series[$b]['monthly'] ?? '0'), 3)
            ?: strcoll($series[$a]['name'], $series[$b]['name']));
        $size = 7.5;
        $swatch = 18.0;
        $valueW = 40.0;
        $gap = 14.0;
        $longest = max(array_map(fn ($s) => self::textWidth($s['name'], $size), $series) ?: [0]);
        $columns = (int) max(1, min(5, count($series), floor(($w + $gap) / ($swatch + 4 + $longest + 6 + $valueW + $gap))));
        // Never wider than the longest entry needs, so each value stays next to its name.
        $colW = min(($w - ($columns - 1) * $gap) / $columns, $swatch + 4 + $longest + 12 + $valueW);
        $nameW = $colW - $swatch - 4 - 6 - $valueW;
        $rows = (int) ceil(count($series) / $columns);
        $lines = [];
        foreach ($order as $i) {
            $lines[$i] = self::wrap($series[$i]['name'], $nameW, $size);
        }
        $out = [self::text(0, $y + 8, count($series) === 1 ? 'Disponibilidad mensual' : 'Disponibilidad mensual, de menor a mayor', 8, ['weight' => 'bold'])];
        $y += 16;
        for ($r = 0; $r < $rows; $r++) {
            $height = 0;
            for ($c = 0; $c < $columns; $c++) {
                $i = $order[$c * $rows + $r] ?? null;
                if ($i === null) {
                    continue;
                }
                $x = $c * ($colW + $gap);
                $out[] = self::line($x, $y + 3.5, $x + $swatch, $y + 3.5, self::color($i), 1.8, self::dash($i));
                foreach ($lines[$i] as $k => $text) {
                    $out[] = self::text($x + $swatch + 4, $y + 6 + $k * $size * self::LEADING, $text, $size);
                }
                $monthly = $series[$i]['monthly'];
                $out[] = self::text($x + $colW - 2, $y + 6, $monthly === null ? 'Sin datos' : $monthly.'%', $size,
                    ['anchor' => 'end', 'weight' => $monthly === null ? 'normal' : 'bold', 'fill' => $monthly === null ? self::MUTED : self::TEXT]);
                $height = max($height, count($lines[$i]) * $size * self::LEADING);
            }
            $y += $height + 3;
        }

        return [implode('', $out), $y];
    }

    /**
     * One small bar chart per area (monthly availability of its groups), three per row, on one common scale. Each row
     * of panels is its own image, so the rows flow over the pages without being cut.
     *
     * @return list<array{svg: string, width: float, height: float}>
     */
    private static function groupBars(array $report): array
    {
        $w = self::WIDTH;
        $areas = array_values(array_filter($report['resumen'], fn ($s) => $s['nivel'] === 'AREA'));
        $groups = [];
        $values = [];
        foreach ($report['resumen'] as $s) {
            if ($s['nivel'] === 'GRUPO') {
                $groups[$s['area'] ?? "\0"][] = $s;
                if ($s['disponibilidad'] !== null) {
                    $values[] = $s['disponibilidad'];
                }
            }
        }
        $scale = self::scale($values);
        $columns = 3;
        $gap = 12.0;
        $panelW = ($w - ($columns - 1) * $gap) / $columns;
        $charts = [];
        foreach (array_chunk($areas, $columns, true) as $chunk => $row) {
            $out = [];
            $y = 0.0;
            if ($chunk === 0) {
                $out[] = self::text(0, 12, 'Disponibilidad mensual de los grupos, por área', 11.5, ['weight' => 'bold']);
                $y = 22.0;
            }
            $panels = [];
            $height = 0.0;
            foreach ($row as $index => $area) {
                $panels[] = self::panel($area, $groups[$area['area'] ?? "\0"] ?? [], $index, $scale, $panelW);
                $height = max($height, end($panels)['height']);
            }
            foreach ($panels as $k => $panel) {
                $x = $k * ($panelW + $gap);
                $out[] = self::rect($x + 0.4, $y + 0.4, $panelW - 0.8, $height - 0.8, '#ffffff', '#c4cbd4', 3);
                $out[] = sprintf('<g transform="translate(%.2F %.2F)">%s</g>', $x, $y, $panel['body']);
            }
            $charts[] = self::svg($w, $y + $height + 2, implode('', $out));
        }

        return $charts;
    }

    /** @return array{body: string, height: float} */
    private static function panel(array $area, array $groups, int $index, array $scale, float $width): array
    {
        $pad = 8.0;
        $size = 7.5;
        $labelW = round(($width - 2 * $pad) * 0.36, 2);
        $valueW = 38.0;
        $barX = $pad + $labelW + 4;
        $barW = $width - $pad - $valueW - 4 - $barX;
        $lower = $scale['lower'];
        $bx = fn (float $v) => $barX + ($v - $lower) / (100 - $lower) * $barW;
        $out = [];

        $titleLines = self::wrap(self::areaName($area['area']), $width - 2 * $pad - 62, 9, true);
        foreach ($titleLines as $k => $text) {
            $out[] = self::text($pad, 14 + $k * 9 * self::LEADING, $text, 9, ['weight' => 'bold', 'fill' => self::color($index)]);
        }
        $out[] = self::text($width - $pad, 14, $area['disponibilidad'] === null ? 'Área: sin datos' : 'Área: '.$area['disponibilidad'].'%', 7.5,
            ['anchor' => 'end', 'fill' => self::MUTED]);
        $y = 14 + (count($titleLines) - 1) * 9 * self::LEADING + 9;
        $top = $y;

        $rows = [];
        foreach ($groups as $group) {
            $lines = self::wrap(self::groupName($group['grupo']), $labelW, $size);
            $rows[] = [$group, $lines, max(count($lines) * $size * self::LEADING, 10) + 4];
        }
        $plotH = array_sum(array_column($rows, 2));
        foreach ($scale['ticks'] as $tick) {
            $out[] = self::line($bx($tick), $top, $bx($tick), $top + $plotH, self::GRID, 0.6);
        }
        foreach ($rows as [$group, $lines, $rowH]) {
            $mid = $y + $rowH / 2;
            foreach ($lines as $k => $text) {
                $out[] = self::text($pad, $mid + 2.6 + ($k - (count($lines) - 1) / 2) * $size * self::LEADING, $text, $size);
            }
            $value = $group['disponibilidad'];
            if ($value === null) {
                $out[] = self::text($barX + 2, $mid + 2.6, 'Sin datos (sin barra)', 7, ['fill' => self::MUTED, 'style' => 'italic']);
                $out[] = self::text($width - $pad, $mid + 2.6, 'Sin datos', $size, ['anchor' => 'end', 'fill' => self::MUTED]);
            } else {
                $out[] = self::rect($barX, $mid - 3.6, max($bx((float) $value) - $barX, 0.6), 7.2, self::color($index));
                $out[] = self::text($width - $pad, $mid + 2.6, $value.'%', $size, ['anchor' => 'end', 'weight' => 'bold']);
            }
            $y += $rowH;
        }
        if ($groups === []) {
            $out[] = self::text($pad, $y + 9, 'Sin grupos en este cálculo.', 7.5, ['fill' => self::MUTED]);
            $y += 14;
        }

        // Axis of the common scale, with its start value written and the break mark when it is not 0 %.
        $out[] = self::line($barX, $top, $barX, $y, self::AXIS, 0.8);
        $out[] = self::line($barX, $y, $barX + $barW, $y, self::AXIS, 0.8);
        if ($scale['zoomed']) {
            $out[] = self::valueAxisBreak($barX + 5, $y);
        }
        $ticks = $scale['ticks'];
        $labelEvery = 1;
        while (count($ticks) > 1 && ($barW / (count($ticks) - 1)) * $labelEvery < self::textWidth(self::pct(100, $scale['decimals']), 6.5) + 3) {
            $labelEvery++;
        }
        foreach ($ticks as $k => $tick) {
            $out[] = self::line($bx($tick), $y, $bx($tick), $y + 2.5, self::AXIS, 0.6);
            // The start of the scale and 100 % are always written; the ticks between only while they fit.
            $last = count($ticks) - 1;
            if ($k === 0 || $k === $last || ($k % $labelEvery === 0 && $last - $k >= $labelEvery)) {
                $out[] = self::text($bx($tick), $y + 10, self::pct($tick, $scale['decimals']), 6.5, ['anchor' => 'middle', 'fill' => self::MUTED]);
            }
        }

        return ['body' => implode('', $out), 'height' => $y + 16];
    }

    // ── SVG primitives ─────────────────────────────────────────────────────────────────────────────────────────

    private static function svg(float $width, float $height, string $body): array
    {
        $svg = sprintf('<?xml version="1.0" encoding="UTF-8"?><svg xmlns="http://www.w3.org/2000/svg" width="%1$.2Fpt" height="%2$.2Fpt" viewBox="0 0 %1$.2F %2$.2F">', $width, $height)
            .$body.'</svg>';

        return ['svg' => $svg, 'width' => $width, 'height' => $height];
    }

    private static function text(float $x, float $y, string $text, float $size, array $o = []): string
    {
        return sprintf('<text x="%.2F" y="%.2F" font-family="%s" font-size="%.2F" fill="%s"%s%s%s%s>%s</text>',
            $x, $y, self::FONT, $size, $o['fill'] ?? self::TEXT,
            isset($o['anchor']) ? ' text-anchor="'.$o['anchor'].'"' : '',
            ($o['weight'] ?? 'normal') === 'bold' ? ' font-weight="bold"' : '',
            isset($o['style']) ? ' font-style="'.$o['style'].'"' : '',
            isset($o['transform']) ? ' transform="'.$o['transform'].'"' : '',
            htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8'));
    }

    private static function line(float $x1, float $y1, float $x2, float $y2, string $color, float $width, ?string $dash = null): string
    {
        return sprintf('<line x1="%.2F" y1="%.2F" x2="%.2F" y2="%.2F" stroke="%s" stroke-width="%.2F"%s/>',
            $x1, $y1, $x2, $y2, $color, $width, $dash === null ? '' : ' stroke-dasharray="'.$dash.'"');
    }

    private static function rect(float $x, float $y, float $w, float $h, string $fill, ?string $stroke = null, float $radius = 0): string
    {
        return sprintf('<rect x="%.2F" y="%.2F" width="%.2F" height="%.2F" fill="%s"%s%s/>', $x, $y, $w, $h, $fill,
            $stroke === null ? '' : ' stroke="'.$stroke.'" stroke-width="0.8"', $radius > 0 ? sprintf(' rx="%.1F"', $radius) : '');
    }

    /** Zigzag on an axis that does not start at 0 % (as on the page). */
    private static function axisBreak(float $x, float $y): string
    {
        return sprintf('<rect x="%.2F" y="%.2F" width="10" height="7" fill="#ffffff"/>', $x - 5, $y - 1)
            .sprintf('<path d="M%1$.2F %2$.2F l2.5 -2 l2.5 2 l2.5 -2 l2.5 2 M%1$.2F %3$.2F l2.5 -2 l2.5 2 l2.5 -2 l2.5 2" fill="none" stroke="%4$s" stroke-width="0.9"/>',
                $x - 5, $y + 2, $y + 6, self::MUTED);
    }

    /** «//» across a horizontal axis that does not start at 0 %. */
    private static function valueAxisBreak(float $x, float $y): string
    {
        return sprintf('<rect x="%.2F" y="%.2F" width="4" height="3" fill="#ffffff"/>', $x - 2, $y - 1.5)
            .sprintf('<path d="M%.2F %.2F l2 -5 M%.2F %.2F l2 -5" fill="none" stroke="%s" stroke-width="0.9"/>', $x - 3, $y + 2.5, $x + 0, $y + 2.5, self::MUTED);
    }

    private static function color(int $index): string
    {
        return self::COLORS[$index % count(self::COLORS)];
    }

    private static function dash(int $index): ?string
    {
        return self::DASHES[intdiv($index, count(self::COLORS)) % count(self::DASHES)];
    }

    private static function pct(float $value, int $decimals): string
    {
        return number_format($value, $decimals, '.', '').'%';
    }

    private static function areaName(?string $area): string
    {
        return $area ?? 'Sin área';
    }

    private static function groupName(?string $group): string
    {
        return $group ?? 'Sin grupo';
    }

    // ── Text measuring (Arial/Helvetica advance widths, 1/1000 em), so labels wrap instead of being cut ────────

    /** Printable ASCII from the space (32) to «~» (126), in order. */
    private const WIDTHS = [278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556,
        556, 556, 556, 556, 278, 278, 584, 584, 584, 556, 1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778,
        667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556, 333, 556, 556, 500, 556, 556, 278, 556, 556, 222,
        222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584];

    public static function textWidth(string $text, float $size, bool $bold = false): float
    {
        $plain = strtr($text, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n', 'Á' => 'A', 'É' => 'E', 'Í' => 'I',
            'Ó' => 'O', 'Ú' => 'U', 'Ñ' => 'N', '›' => '>', '·' => '.', '–' => '-', '—' => 'M']);
        $total = 0;
        foreach (mb_str_split($plain) as $char) {
            $code = ord($char);
            $total += strlen($char) === 1 && $code >= 32 && $code <= 126 ? self::WIDTHS[$code - 32] : 720;
        }

        // Bold Arial is a little wider; a small margin covers kerning and rendering differences.
        return $total / 1000 * $size * ($bold ? 1.1 : 1.0) * 1.04;
    }

    /** @return list<string> lines no wider than $width; a word longer than a line is split, never dropped */
    public static function wrap(string $text, float $width, float $size, bool $bold = false): array
    {
        $lines = [];
        $line = '';
        foreach (preg_split('/\s+/u', trim($text)) ?: [] as $word) {
            $candidate = $line === '' ? $word : $line.' '.$word;
            if (self::textWidth($candidate, $size, $bold) <= $width) {
                $line = $candidate;
                continue;
            }
            if ($line !== '') {
                $lines[] = $line;
            }
            $line = '';
            foreach (mb_str_split($word) as $char) {
                if ($line !== '' && self::textWidth($line.$char, $size, $bold) > $width) {
                    $lines[] = $line;
                    $line = '';
                }
                $line .= $char;
            }
        }
        if ($line !== '' || $lines === []) {
            $lines[] = $line;
        }

        return $lines;
    }
}
