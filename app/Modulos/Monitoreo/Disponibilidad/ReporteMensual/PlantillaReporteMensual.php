<?php

namespace App\Modulos\Monitoreo\Disponibilidad\ReporteMensual;

use PhpOffice\PhpWord\TemplateProcessor;

/**
 * The Word template of the monthly report with the few operations PhpWord's TemplateProcessor lacks: removing a
 * placeholder's whole paragraph (so no empty line is left) and inserting vector (SVG) charts. LibreOffice keeps an
 * SVG image as vector graphics when it converts the DOCX to PDF, so charts print sharply.
 */
final class PlantillaReporteMensual extends TemplateProcessor
{
    private const EMU_PER_PT = 12700;
    private const REPORT_TITLE = 'REPORTE MENSUAL DE DISPONIBILIDAD DE INFRAESTRUCTURA TECNOLÓGICA.';

    private int $drawingId = 1000;

    /** Replace the fixed title in the Word header for a specific report view. */
    public function setHeaderTitle(string $title): void
    {
        $found = false;
        foreach ($this->tempDocumentHeaders as $index => $xml) {
            if (! str_contains($xml, self::REPORT_TITLE)) {
                continue;
            }
            $this->tempDocumentHeaders[$index] = str_replace(self::REPORT_TITLE,
                htmlspecialchars($title, ENT_XML1 | ENT_QUOTES, 'UTF-8'), $xml);
            $found = true;
        }
        if (! $found) {
            throw new \RuntimeException('No se encontró el título del reporte en la plantilla.');
        }
    }

    /** Style the report-view title below the month in navy blue. */
    public function setHeaderScopeColor(): void
    {
        $styled = 0;
        foreach ($this->tempDocumentHeaders as $index => $xml) {
            $this->tempDocumentHeaders[$index] = (string) preg_replace_callback(self::paragraphPattern('alcance'),
                static function (array $match) use (&$styled): string {
                    $paragraph = (string) preg_replace('#</w:rPr>#', '<w:color w:val="26364A"/></w:rPr>', $match[0], 1, $count);
                    $styled += $count;

                    return $paragraph;
                }, $xml, 1);
        }
        if ($styled !== 1) {
            throw new \RuntimeException('No se encontró el estilo del encabezado del reporte.');
        }
    }

    /** Removes the body paragraph that holds ${macro}. */
    public function deleteParagraph(string $macro): void
    {
        $this->tempDocumentMainPart = (string) preg_replace(self::paragraphPattern($macro), '', $this->tempDocumentMainPart, 1);
    }

    /** Keep the period and general availability, removing node counts from the areas-only summary. */
    public function removeNodeCountRows(): void
    {
        $removed = 0;
        $this->tempDocumentMainPart = (string) preg_replace_callback('#<w:tr(?:\s[^>]*)?>.*?</w:tr>#s',
            static function (array $match) use (&$removed): string {
                foreach (['${etiquetaNodos}', '${NodosDisponibles}', '${NodosSinDatos}'] as $macro) {
                    if (str_contains($match[0], $macro)) {
                        $removed++;

                        return '';
                    }
                }

                return $match[0];
            }, $this->tempDocumentMainPart);
        if ($removed !== 3) {
            throw new \RuntimeException('No se encontraron los conteos de nodos en la plantilla.');
        }
    }

    /**
     * Replaces the paragraph of ${macro} with one centered paragraph per chart. Each chart is a single inline image,
     * so Word/LibreOffice move a chart that does not fit to the next page instead of cutting it.
     *
     * @param  list<array{svg: string, width: float, height: float}>  $charts  sizes in points
     * @param  bool  $breakAfter  start the content after the charts on a new page
     */
    public function replaceWithCharts(string $macro, array $charts, bool $breakAfter): void
    {
        $part = $this->getMainPartName();
        if (! str_contains($this->tempDocumentContentTypes, 'Extension="svg"')) {
            $this->tempDocumentContentTypes = str_replace('</Types>', '<Default Extension="svg" ContentType="image/svg+xml"/></Types>', $this->tempDocumentContentTypes);
        }
        $xml = '';
        foreach ($charts as $index => $chart) {
            $rid = 'rId'.$this->getNextRelationsIndex($part);
            $name = 'grafica-'.($index + 1).'-'.$rid.'.svg';
            $this->zipClass->addFromString('word/media/'.$name, $chart['svg']);
            $this->tempDocumentRelations[$part] = str_replace('</Relationships>',
                '<Relationship Id="'.$rid.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/'.$name.'"/></Relationships>',
                $this->tempDocumentRelations[$part]);
            $xml .= '<w:p><w:pPr><w:spacing w:before="60" w:after="60"/><w:jc w:val="center"/></w:pPr><w:r>'
                .$this->drawing($rid, $chart['width'], $chart['height'], 'Gráfica '.($index + 1)).'</w:r></w:p>';
        }
        $where = $this->findContainingXmlBlockForMacro($macro, 'w:p');
        if (! is_array($where)) {
            return;
        }
        $after = $this->getSlice($where['end']);
        if ($breakAfter) {
            // On the next paragraph, not as an extra page-break paragraph: never leaves an empty page.
            // (The template's next paragraph has no w:pStyle, which would have to precede w:pageBreakBefore.)
            $after = preg_match('#^\s*<w:p(?:\s[^>]*)?>\s*<w:pPr>#', $after)
                ? (string) preg_replace('#^(\s*<w:p(?:\s[^>]*)?>\s*<w:pPr>)#', '$1<w:pageBreakBefore/>', $after, 1)
                : (string) preg_replace('#^(\s*<w:p(?:\s[^>]*)?>)#', '$1<w:pPr><w:pageBreakBefore/></w:pPr>', $after, 1);
        }
        $this->tempDocumentMainPart = $this->getSlice(0, $where['start']).$xml.$after;
    }

    private function drawing(string $rid, float $widthPt, float $heightPt, string $title): string
    {
        $cx = (int) round($widthPt * self::EMU_PER_PT);
        $cy = (int) round($heightPt * self::EMU_PER_PT);
        $id = $this->drawingId++;
        $title = htmlspecialchars($title, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        return '<w:drawing><wp:inline distT="0" distB="0" distL="0" distR="0"'
            .' xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing"'
            .' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"'
            .' xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture">'
            .'<wp:extent cx="'.$cx.'" cy="'.$cy.'"/><wp:docPr id="'.$id.'" name="'.$title.'" descr="'.$title.'"/>'
            .'<a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture"><pic:pic>'
            .'<pic:nvPicPr><pic:cNvPr id="'.$id.'" name="'.$title.'"/><pic:cNvPicPr/></pic:nvPicPr>'
            .'<pic:blipFill><a:blip r:embed="'.$rid.'"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
            .'<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="'.$cx.'" cy="'.$cy.'"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr>'
            .'</pic:pic></a:graphicData></a:graphic></wp:inline></w:drawing>';
    }

    private static function paragraphPattern(string $macro): string
    {
        return '#<w:p[ >](?:(?!<w:p[ >]|</w:p>).)*?'.preg_quote('${'.$macro.'}', '#').'.*?</w:p>#s';
    }
}
