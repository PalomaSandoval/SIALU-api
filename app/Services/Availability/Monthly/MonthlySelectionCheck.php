<?php

namespace App\Services\Availability\Monthly;

use App\Integrations\Orion\OrionAvailabilityStatsParser as Parser;
use Throwable;

/**
 * Checks run before a capture becomes the current report of its closed month. Pure: the caller passes stored rows
 * and the report/PDF built from them. Every method returns the list of problems found (empty = OK).
 *
 * 1. nodes(): each node's stored «Last Month» (TextoMesAnterior / DispMesAnterior) is exactly the «Last Month» row of
 *    its own original GetAvailabilityStats answer (RespuestaOrion); non-OK nodes carry no percentage.
 * 2. summaries(): group, area and general averages stored for the month are recomputed from those per-node values.
 * 3. report(): the report users will see and the PDF rows/fields come from that capture and show those same values.
 */
final class MonthlySelectionCheck
{
    /**
     * @param  iterable<object|array>  $rows  movdDispCapturaNodo rows (NodoOrigen, Estado, RespuestaOrion, TextoMesAnterior, DispMesAnterior)
     * @return array{0: list<string>, 1: array<int, ?int>} problems, and expected thousandths by node_id (null when not OK)
     */
    public static function nodes(iterable $rows): array
    {
        $problems = [];
        $expected = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            $id = (int) $row['NodoOrigen'];
            $stored = $row['DispMesAnterior'] === null ? null : MonthlyCaptureRepository::thousandths($row['DispMesAnterior']);
            if ($row['Estado'] !== 'OK') {
                $expected[$id] = null;
                if ($stored !== null || $row['TextoMesAnterior'] !== null) {
                    $problems[] = "Nodo $id ({$row['Estado']}) tiene un porcentaje guardado.";
                }

                continue;
            }
            try {
                $periods = Parser::parse((string) $row['RespuestaOrion']);
                $text = array_column($periods, 'texto', 'periodo')['Last Month'];
                $value = Parser::thousandths($text);
            } catch (Throwable $e) {
                $problems[] = "Nodo $id: su respuesta de Orion no contiene un «Last Month» válido.";
                $expected[$id] = $stored;

                continue;
            }
            $expected[$id] = $value;
            if ($text !== $row['TextoMesAnterior'] || $value !== $stored) {
                $problems[] = "Nodo $id: guardado ".var_export($row['TextoMesAnterior'], true).' / '.($stored === null ? 'null' : MonthlyReportBuilder::format($stored))
                    ." pero su respuesta de Orion dice «Last Month» $text.";
            }
        }

        return [$problems, $expected];
    }

    /**
     * @param  list<array{node_id:int, nombre:?string, area:?string, grupo:?string, estado:string}>  $nodes  labels of the capture
     * @param  array<int, ?int>  $expected  from nodes()
     * @param  list<array>  $stored  stored summary rows of the month, in Orden
     * @return list<string>
     */
    public static function summaries(array $nodes, array $expected, array $stored): array
    {
        $input = array_map(fn ($n) => ['node_id' => $n['node_id'], 'nombre' => $n['nombre'], 'area' => $n['area'], 'grupo' => $n['grupo'],
            'estado' => $n['estado'], 'milesimas' => $n['estado'] === 'OK' ? ($expected[$n['node_id']] ?? null) : null], $nodes);
        try {
            $recomputed = MonthlyReportBuilder::build($input, [], [])['resumen'];
        } catch (Throwable $e) {
            return ['No se pudieron recalcular los promedios: '.$e->getMessage()];
        }
        if (count($recomputed) !== count($stored)) {
            return ['Los subtotales guardados ('.count($stored).') no corresponden a los recalculados ('.count($recomputed).').'];
        }
        $problems = [];
        foreach ($recomputed as $i => $r) {
            $s = $stored[$i];
            foreach (['nivel', 'area', 'grupo', 'incluidos', 'suma_milesimas', 'disponibilidad'] as $key) {
                if ($r[$key] !== $s[$key]) {
                    $problems[] = 'Subtotal '.$r['nivel'].' '.($r['area'] ?? 'Sin área').' / '.($r['grupo'] ?? '-').": $key guardado "
                        .var_export($s[$key], true).', recalculado '.var_export($r[$key], true).'.';
                }
            }
        }

        return $problems;
    }

    /**
     * @param  array  $report  MonthlyReportService::report() with the candidate selected
     * @param  array<int, ?int>  $expected  from nodes()
     * @param  list<array{node_id:?int, values:list<string>}>  $pdfRows  MonthlyReportPdf::rows($report)
     * @param  array<string, string>  $pdfFields  MonthlyReportPdf::fields($report)
     * @return list<string>
     */
    public static function report(array $report, int $captureId, array $expected, array $pdfRows, array $pdfFields): array
    {
        $problems = [];
        if (($report['captura']['id'] ?? null) !== $captureId) {
            return ['El reporte del mes usaría la captura '.var_export($report['captura']['id'] ?? null, true)." y no la $captureId."];
        }
        if ($report['estado_mes'] !== 'validado' || ($report['captura']['seleccionada'] ?? false) !== true) {
            $problems[] = 'El reporte no quedaría como mes validado con la captura seleccionada.';
        }
        if (($report['captura']['integridad_verificada'] ?? false) !== true) {
            $problems[] = 'La captura no coincide con su hash.';
        }
        $shown = [];
        foreach ($report['nodos'] as $n) {
            $shown[$n['node_id']] = $n['disponibilidad'];
            $want = $expected[$n['node_id']] ?? null;
            if (! array_key_exists($n['node_id'], $expected) || $n['disponibilidad'] !== ($want === null ? null : MonthlyReportBuilder::format($want))) {
                $problems[] = 'Reporte, nodo '.$n['node_id'].': muestra '.var_export($n['disponibilidad'], true).' y su «Last Month» es '
                    .($want === null ? 'sin valor' : MonthlyReportBuilder::format($want)).'.';
            }
        }
        if (count($shown) !== count($expected)) {
            $problems[] = 'El reporte muestra '.count($shown).' nodos y la captura tiene '.count($expected).'.';
        }
        $pdfNodes = 0;
        foreach ($pdfRows as $row) {
            if ($row['node_id'] === null) {
                continue;
            }
            $pdfNodes++;
            $value = $shown[$row['node_id']] ?? null;
            $cell = end($row['values']);
            if ($value !== null && $cell !== $value.' %') {
                $problems[] = 'PDF, nodo '.$row['node_id'].": muestra $cell y el reporte $value %.";
            }
        }
        if ($pdfNodes !== count($shown)) {
            $problems[] = "El PDF tendría $pdfNodes nodos y el reporte ".count($shown).'.';
        }
        $general = $report['resumen'][0]['disponibilidad'] ?? null;
        if (($pdfFields['disponibilidadGeneral'] ?? null) !== ($general === null ? 'Sin datos' : $general.' %')) {
            $problems[] = 'PDF: la disponibilidad general no coincide con el reporte.';
        }
        return $problems;
    }
}
