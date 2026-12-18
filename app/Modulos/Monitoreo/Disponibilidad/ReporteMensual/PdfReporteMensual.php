<?php

namespace App\Modulos\Monitoreo\Disponibilidad\ReporteMensual;

use Carbon\CarbonImmutable;
use PhpOffice\PhpWord\Element\Table;
use PhpOffice\PhpWord\Element\Text;
use PhpOffice\PhpWord\Settings;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Fills the editable Word template with values from a stored monthly report (disp-mensual-v2): the day columns and
 * the last column show availability, with exactly the text shown on screen.
 *
 * Template placeholders: ${mes} ${anio} ${alcance} (report-view title below the month)
 * ${fecha} ${hora} ${marcaParcial} ${etiquetaNodos} ${NumeroNodos} ${NodosDisponibles} ${NodosSinDatos} ${periodo}
 * ${etiquetaDisponibilidad} ${disponibilidadGeneral} ${GRAFICAS} (paragraph removed unless charts are requested)
 * ${TABLA_REPORTE}. With an area, group or node scope only the rows of that scope are written and the figures above
 * the table are those of the scope's own summary row. Charts: GraficasReporteMensual.
 */
class PdfReporteMensual
{
    private const MONTHS = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

    private const TEMPLATE = 'reports/Plantilla Reporte Mensual.docx';

    public const MONTH_HEADER = 'Disponibilidad mensual';

    /** Name used for every PDF download of the report's month. */
    public static function filename(array $report): string
    {
        [$year, $month] = explode('-', $report['mes']);

        return 'Estadisticas de los enlaces y nodos '.self::MONTHS[(int) $month - 1].' del '.$year.'.pdf';
    }

    /** @param  bool  $charts  add the charts before the table (GraficasReporteMensual) */
    public static function render(array $report, ?AlcanceReporteMensual $scope = null, bool $charts = false, string $tableMode = 'completa'): string
    {
        $scope ??= AlcanceReporteMensual::general();
        $templatePath = resource_path(self::TEMPLATE);
        if (! is_file($templatePath)) {
            throw new RuntimeException('No se encontró la plantilla de Word del reporte mensual.');
        }
        $directory = storage_path('app').DIRECTORY_SEPARATOR.'sialu-report-'.bin2hex(random_bytes(8));
        if (! mkdir($directory, 0700)) {
            throw new RuntimeException('No se pudo crear el directorio temporal del reporte.');
        }
        $previousEscaping = Settings::isOutputEscapingEnabled();
        Settings::setOutputEscapingEnabled(true);
        try {
            $template = new PlantillaReporteMensual($templatePath);
            if ($tableMode === 'areas') {
                $template->setHeaderTitle('REPORTE MENSUAL DE DISPONIBILIDAD POR ÁREAS.');
                $template->removeNodeCountRows();
            }
            $template->setHeaderScopeColor();
            $fields = self::fields($report, $scope, $tableMode);
            $subject = $scope->subject() ?? ($report['resumen'][0] ?? null);
            $general = $subject['disponibilidad'] ?? null;
            if ($general !== null && is_numeric($general) && bccomp($general, '100', 3) === 0) {
                $template->setComplexValue('disponibilidadGeneral', new Text($fields['disponibilidadGeneral'],
                    ['name' => 'Arial', 'size' => 7, 'bold' => true, 'color' => '007A36']));
                unset($fields['disponibilidadGeneral']);
            }
            $template->setValues($fields);
            if ($charts) {
                // Every scope keeps the chart section separate from the table and its explanatory notes.
                $template->replaceWithCharts('GRAFICAS', GraficasReporteMensual::build($report, $scope), true);
            } else {
                $template->deleteParagraph('GRAFICAS');
            }
            $template->setComplexBlock('TABLA_REPORTE', self::table(self::tableReport($report, $scope, $tableMode), $scope->type === 'general'));
            $docxPath = $directory.DIRECTORY_SEPARATOR.'reporte.docx';
            $template->saveAs($docxPath);
            unset($template);
            clearstatcache(true, $docxPath);
            $docxBytes = is_file($docxPath) ? filesize($docxPath) : false;
            $archive = new \ZipArchive;
            $zipStatus = $docxBytes ? $archive->open($docxPath) : false;
            if ($zipStatus === true) {
                $archive->close();
            } else {
                throw new RuntimeException('La plantilla rellenada no es un DOCX válido (bytes: '.var_export($docxBytes, true).', zip: '.var_export($zipStatus, true).').');
            }
            $binary = self::libreOfficeBinary();
            $profile = str_replace('\\', '/', $directory).'/profile';
            // The PHP web server adds HTTP_* and other request variables to child processes.
            // LibreOffice cannot open DOCX files with that inherited environment on Windows.
            $cleanEnv = array_fill_keys(array_keys(array_merge($_ENV, getenv())), false);
            foreach (['SystemRoot', 'SystemDrive', 'WINDIR', 'PATH', 'PATHEXT', 'COMSPEC', 'TEMP', 'TMP',
                'USERPROFILE', 'APPDATA', 'LOCALAPPDATA', 'HOMEDRIVE', 'HOMEPATH'] as $key) {
                $cleanEnv[$key] = getenv($key);
            }
            $process = new Process([
                $binary, '-env:UserInstallation=file:///'.ltrim($profile, '/'), '--headless',
                '--convert-to', 'pdf:writer_pdf_Export', '--outdir', $directory, $docxPath,
            ], $directory, $cleanEnv);
            $process->setTimeout(120);
            $process->run();
            $pdfPath = $directory.DIRECTORY_SEPARATOR.'reporte.pdf';
            if (! $process->isSuccessful() || ! is_file($pdfPath)) {
                throw new RuntimeException('LibreOffice no pudo convertir el reporte: '.$process->getErrorOutput());
            }
            $pdf = file_get_contents($pdfPath);
            if ($pdf === false || ! str_starts_with($pdf, '%PDF-')) {
                throw new RuntimeException('El PDF generado no es válido.');
            }

            return $pdf;
        } finally {
            Settings::setOutputEscapingEnabled($previousEscaping);
            self::removeTemporaryDirectory($directory);
        }
    }

    /** Restrict the PDF table to the rows shown by the current screen view. */
    public static function tableReport(array $report, AlcanceReporteMensual $scope, string $tableMode = 'completa'): array
    {
        if (! in_array($tableMode, ['completa', 'areas', 'grupos'], true)
            || ($tableMode === 'areas' && $scope->type !== 'general')
            || ($tableMode === 'grupos' && $scope->type !== 'area')) {
            throw new \InvalidArgumentException('La tabla solicitada no corresponde al alcance.');
        }
        $report = $scope->apply($report);
        if ($tableMode === 'areas') {
            $report['resumen'] = array_values(array_filter($report['resumen'], fn ($row) => $row['nivel'] === 'AREA'));
            $report['nodos'] = [];
        } elseif ($tableMode === 'grupos') {
            $report['resumen'] = array_values(array_filter($report['resumen'], fn ($row) => $row['nivel'] === 'GRUPO'));
            $report['nodos'] = [];
        }

        return $report;
    }

    /** Title shown below the month for each report view. */
    public static function detailTitle(AlcanceReporteMensual $scope, string $tableMode = 'completa'): string
    {
        $area = $scope->area['area'] ?? 'Sin área';
        $group = $scope->group['grupo'] ?? 'Sin grupo';

        return match (true) {
            $scope->type === 'general' && $tableMode === 'areas' => 'Reporte por áreas',
            $scope->type === 'general' => 'Reporte completo: áreas, grupos y nodos',
            $scope->type === 'area' => 'Disponibilidad diaria de los grupos del área '.$area,
            $scope->type === 'grupo' => 'Reporte de nodos del grupo '.$group.' (Área: '.$area.')',
            default => 'Reporte del nodo '.($scope->node['nombre'] ?? 'Nodo sin nombre').' (#'.$scope->node['node_id'].')',
        };
    }

    /**
     * All values come from the stored report; this class does not recalculate availability. With a scope, the counts
     * and availability above the table are those of the scope (its area, group or node row), never the global ones.
     */
    public static function fields(array $report, ?AlcanceReporteMensual $scope = null, string $tableMode = 'completa'): array
    {
        $scope ??= AlcanceReporteMensual::general();
        [$year, $month] = explode('-', $report['mes']);
        $calc = $report['calculo'];
        $general = $scope->subject() ?? ($report['resumen'][0] ?? null);
        $counts = $scope->type === 'general' ? ($calc['conteos'] ?? null) : $scope->counts();
        $offset = $calc === null ? -360 : (int) round((CarbonImmutable::parse($calc['reloj_orion']['local'], 'UTC')->getTimestamp()
            - CarbonImmutable::parse($calc['reloj_orion']['utc'])->getTimestamp()) / 900) * 15;
        $generated = CarbonImmutable::now('UTC')->addMinutes($offset);
        $count = fn (string $key) => $calc === null || $counts === null ? '—' : (string) $counts[$key];

        return [
            'mes' => ucfirst(self::MONTHS[(int) $month - 1]), 'anio' => $year,
            'fecha' => $generated->format('d/m/Y'), 'hora' => $generated->format('H:i'),
            'NumeroNodos' => $count('total'), 'NodosDisponibles' => $count('con_datos'), 'NodosSinDatos' => $count('sin_datos'),
            'periodo' => match (true) {
                $calc === null => '—',
                $report['provisional'] => self::localText($calc['periodo']['local_desde']).' a '.self::localText($calc['periodo']['local_hasta']).' (provisional)',
                default => sprintf('01/%s/%s al %02d/%s/%s', $month, $year, $report['dias_mes'], $month, $year),
            },
            'alcance' => self::detailTitle($scope, $tableMode),
            'etiquetaNodos' => match ($scope->type) {
                'area' => 'Nodos del área', 'grupo' => 'Nodos del grupo', 'nodo' => 'Nodos incluidos', default => 'Nodos Totales',
            },
            'etiquetaDisponibilidad' => match ($scope->type) {
                'area' => 'DISPONIBILIDAD DEL ÁREA', 'grupo' => 'DISPONIBILIDAD DEL GRUPO', 'nodo' => 'DISPONIBILIDAD DEL NODO', default => 'DISPONIBILIDAD GENERAL',
            },
            'disponibilidadGeneral' => self::percent($general['disponibilidad'] ?? null, 'Sin datos'),
            'marcaParcial' => $report['provisional'] && $calc !== null ? 'PROVISIONAL — datos hasta el '.self::localText($calc['periodo']['local_hasta']) : '',
        ];
    }

    private static function table(array $report, bool $colorAreas = false): Table
    {
        $days = (int) $report['dias_mes'];
        $fixed = [560, 560, 1250];
        $last = 760;
        $dayWidth = (int) floor((14976 - array_sum($fixed) - $last) / $days);
        $widths = array_merge($fixed, array_fill(0, $days, $dayWidth), [$last]);
        $table = new Table(['borderSize' => 3, 'borderColor' => 'A6ADB5', 'cellMargin' => 8, 'layout' => 'fixed']);
        $font = ['name' => 'Arial', 'size' => 6, 'bold' => true, 'color' => 'FFFFFF'];
        $center = ['spaceAfter' => 0, 'alignment' => 'center'];
        $head = ['bgColor' => '26364A', 'valign' => 'center'];
        // A single header row repeats reliably when LibreOffice converts the DOCX to PDF.
        $table->addRow(null, ['cantSplit' => true, 'tblHeader' => true]);
        foreach (['Área', 'Grupo', 'Nodo'] as $i => $label) {
            $table->addCell($widths[$i], $head)->addText($label, $font, ['spaceAfter' => 0]);
        }
        for ($day = 1; $day <= $days; $day++) {
            $table->addCell($dayWidth, $head)->addText((string) $day, $font, $center);
        }
        $table->addCell($last, $head)->addText(self::MONTH_HEADER, array_merge($font, ['size' => 5]), $center);
        foreach (self::rows($report, $colorAreas) as $row) {
            self::addRow($table, $widths, $row['values'], $row['fill'], $row['bold'], $colorAreas && $row['nivel'] === 'AREA');
        }

        return $table;
    }

    /**
     * Every body row of the PDF table, after the repeated header, in order.
     *
     * @return list<array{node_id: ?int, nivel: ?string, values: list<string>, fill: ?string, bold: bool}>
     */
    public static function rows(array $report, bool $colorAreas = false): array
    {
        $days = (int) $report['dias_mes'];
        $rows = [];
        $areaIndex = 0;
        $nodesByGroup = [];
        foreach ($report['nodos'] as $node) {
            $nodesByGroup[($node['area'] ?? "\0")."\x1F".($node['grupo'] ?? "\0")][] = $node;
        }
        foreach ($report['resumen'] as $summary) {
            if ($summary['nivel'] === 'GENERAL') {
                continue;
            }
            $isArea = $summary['nivel'] === 'AREA';
            $values = [$summary['area'] ?? 'Sin área', $isArea ? '' : ($summary['grupo'] ?? 'Sin grupo'), $isArea ? '' : 'Resumen del grupo'];
            for ($day = 1; $day <= $days; $day++) {
                $values[] = self::dailyAvailability($summary['caida_por_dia'][$day] ?? null);
            }
            $values[] = self::tablePercent($summary['disponibilidad']);
            $fill = $isArea && $colorAreas
                ? GraficasReporteMensual::areaColor($areaIndex, $summary['area'])
                : ($isArea ? 'E3D0EF' : 'D9ECE6');
            $rows[] = ['node_id' => null, 'nivel' => $summary['nivel'], 'values' => $values, 'fill' => $fill, 'bold' => true];
            if ($isArea) {
                $areaIndex++;
                continue;
            }
            foreach ($nodesByGroup[($summary['area'] ?? "\0")."\x1F".($summary['grupo'] ?? "\0")] ?? [] as $node) {
                // Área y grupo se leen en la fila de resumen inmediatamente anterior.
                $values = ['', '', ($node['nombre'] ?? 'Nodo sin nombre').' #'.$node['node_id']];
                for ($day = 1; $day <= $days; $day++) {
                    $values[] = self::dailyAvailability($node['caida_por_dia'][$day] ?? null);
                }
                $values[] = self::tablePercent($node['disponibilidad']);
                $rows[] = ['node_id' => (int) $node['node_id'], 'nivel' => null, 'values' => $values, 'fill' => null, 'bold' => false];
            }
        }

        return $rows;
    }

    /**
     * "44.220" → "44.220%"; null → the
     * no-data text. The screen writes exactly the same text.
     */
    public static function percent(?string $value, string $none): string
    {
        return $value === null ? $none : $value.'%';
    }

    public static function tablePercent(?string $value): string
    {
        return self::percent($value, 'Sin datos');
    }

    /** Stored day values are drop percentages; show their complement as availability. */
    public static function dailyAvailability(?string $drop): string
    {
        if ($drop === null) {
            return 's/d';
        }
        $availability = bcsub('100.000', $drop, 3);

        if ($availability === '100.000') {
            return '';
        }

        return substr($availability, 0, -2);
    }

    private static function addRow(Table $table, array $widths, array $values, ?string $fill = null, bool $bold = false, bool $coloredArea = false): void
    {
        $table->addRow(null, ['cantSplit' => true]);
        $whiteText = $coloredArea && $fill !== null && self::darkBackground($fill);
        foreach ($values as $index => $value) {
            $cell = $table->addCell($widths[$index], $fill === null ? [] : ['bgColor' => $fill]);
            // Arial Narrow keeps availability values inside the narrow day columns.
            $day = $index >= 3 && $index < count($values) - 1;
            $monthly = $index === count($values) - 1;
            $number = str_replace("\u{00A0}%", '', (string) $value);
            $unavailable = ($day || $monthly) && is_numeric($number) && bccomp($number, '0', 3) === 0;
            $fullyAvailable = $monthly && is_numeric($number) && bccomp($number, '100', 3) === 0;
            $size = match (true) { $index < 2 => 5.5, $index === 2 => 6.5, default => 8 };
            $font = ['name' => $index < 3 ? 'Arial' : 'Arial Narrow', 'size' => $size,
                'bold' => ($bold && ! $day) || $unavailable || $fullyAvailable];
            if ($whiteText) {
                $font['color'] = 'FFFFFF';
            } elseif ($unavailable) {
                $font['color'] = 'B01818';
            } elseif ($fullyAvailable) {
                $font['color'] = '007A36';
            }
            $cell->addText((string) $value, $font,
                ['spaceAfter' => 0, 'alignment' => $index >= 3 ? 'center' : 'left']);
        }
    }

    private static function darkBackground(string $color): bool
    {
        $channels = array_map(function (int $offset) use ($color): float {
            $value = hexdec(substr($color, $offset, 2)) / 255;

            return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, [0, 2, 4]);

        return $channels[0] * 0.2126 + $channels[1] * 0.7152 + $channels[2] * 0.0722 < 0.179;
    }

    private static function localText(string $local): string
    {
        return CarbonImmutable::parse($local, 'UTC')->format('d/m/Y H:i');
    }

    private static function libreOfficeBinary(): string
    {
        $configured = config('sialu.libreoffice_path');
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }
        $local = getenv('LOCALAPPDATA');
        foreach (array_filter([
            $local ? $local.'\\Programs\\LibreOfficePortable\\App\\libreoffice\\program\\soffice.com' : null,
            'C:\\Program Files\\LibreOffice\\program\\soffice.com',
            'C:\\Program Files\\LibreOffice\\program\\soffice.exe',
        ]) as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return 'libreoffice';
    }

    private static function removeTemporaryDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($directory);
    }
}
