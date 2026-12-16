<?php

namespace App\Modulos\Monitoreo\Disponibilidad\ReporteMensual;

use InvalidArgumentException;

/**
 * Part of a stored monthly report to export: the whole report, one area, one group or one node. The scope is
 * validated against the report itself (never trusted from the client) and only selects rows of the stored
 * calculation; no percentage is recalculated.
 *
 * Query parameters (GET /meses/{mes}/pdf):
 * - alcance: general (default) | area | grupo | nodo
 * - area, grupo: the label as a JSON array of one element, so that the report's «Sin área» / «Sin grupo» (null)
 *   cannot be confused with a label literally written that way: ["CCTV"], [null]. A group is identified by its
 *   area and its label, since two areas may have groups with the same name.
 * - nodo: NodeID; it must belong to the given area and group.
 */
final class AlcanceReporteMensual
{
    public const TYPES = ['general', 'area', 'grupo', 'nodo'];

    /** Longest accepted JSON text of an area or group parameter. */
    private const MAX_JSON = 2048;

    /**
     * @param  array|null  $area  AREA summary row of the report
     * @param  array|null  $group  GRUPO summary row of the report
     * @param  array|null  $node  node row of the report
     */
    private function __construct(
        public readonly string $type,
        public readonly ?array $area = null,
        public readonly ?array $group = null,
        public readonly ?array $node = null,
    ) {}

    public static function general(): self
    {
        return new self('general');
    }

    /** @throws InvalidArgumentException when the scope is malformed or not part of this report */
    public static function fromQuery(array $query, array $report): self
    {
        $type = $query['alcance'] ?? 'general';
        if (! is_string($type) || ! in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException('El alcance debe ser general, area, grupo o nodo.');
        }
        $needs = ['general' => [], 'area' => ['area'], 'grupo' => ['area', 'grupo'], 'nodo' => ['area', 'grupo', 'nodo']][$type];
        foreach (['area', 'grupo', 'nodo'] as $key) {
            $given = array_key_exists($key, $query);
            if ($given && ! in_array($key, $needs, true)) {
                throw new InvalidArgumentException("El parámetro «{$key}» no corresponde al alcance {$type}.");
            }
            if (! $given && in_array($key, $needs, true)) {
                throw new InvalidArgumentException("Falta el parámetro «{$key}» para el alcance {$type}.");
            }
        }
        if ($type === 'general') {
            return self::general();
        }

        $areaLabel = self::label($query['area'], 'área');
        $area = self::first($report['resumen'], fn ($s) => $s['nivel'] === 'AREA' && $s['area'] === $areaLabel);
        if ($area === null) {
            throw new InvalidArgumentException('El área no existe en el reporte de '.$report['mes'].'.');
        }
        if ($type === 'area') {
            return new self('area', $area);
        }

        $groupLabel = self::label($query['grupo'], 'grupo');
        $group = self::first($report['resumen'], fn ($s) => $s['nivel'] === 'GRUPO' && $s['area'] === $areaLabel && $s['grupo'] === $groupLabel);
        if ($group === null) {
            throw new InvalidArgumentException('El grupo no existe en esa área del reporte de '.$report['mes'].'.');
        }
        if ($type === 'grupo') {
            return new self('grupo', $area, $group);
        }

        $id = $query['nodo'];
        if (! is_string($id) || ! ctype_digit($id) || strlen($id) > 10) {
            throw new InvalidArgumentException('El nodo debe ser un número.');
        }
        $node = self::first($report['nodos'], fn ($n) => (int) $n['node_id'] === (int) $id && $n['area'] === $areaLabel && $n['grupo'] === $groupLabel);
        if ($node === null) {
            throw new InvalidArgumentException('El nodo no existe en ese grupo del reporte de '.$report['mes'].'.');
        }

        return new self('nodo', $area, $group, $node);
    }

    /**
     * The report restricted to the scope, in the stored order: the context summaries (area, group) and the nodes
     * below them. The GENERAL row is kept only for the whole report.
     */
    public function apply(array $report): array
    {
        if ($this->type === 'general') {
            return $report;
        }
        $area = $this->area['area'];
        $report['resumen'] = array_values(array_filter($report['resumen'], fn ($s) => match ($s['nivel']) {
            'AREA' => $s['orden'] === $this->area['orden'],
            'GRUPO' => $this->group === null ? $s['area'] === $area : $s['orden'] === $this->group['orden'],
            default => false,
        }));
        $report['nodos'] = array_values(array_filter($report['nodos'], fn ($n) => match ($this->type) {
            'area' => $n['area'] === $area,
            'grupo' => $n['area'] === $area && $n['grupo'] === $this->group['grupo'],
            'nodo' => (int) $n['node_id'] === (int) $this->node['node_id'],
        }));

        return $report;
    }

    /** Row whose figures describe the whole scope (null for the general report: use the GENERAL summary). */
    public function subject(): ?array
    {
        return $this->node ?? $this->group ?? $this->area;
    }

    /** Node counts of the scope, as stored. */
    public function counts(): array
    {
        if ($this->node !== null) {
            $with = $this->node['disponibilidad'] !== null ? 1 : 0;

            return ['total' => 1, 'con_datos' => $with, 'sin_datos' => 1 - $with];
        }
        $s = $this->subject();

        return ['total' => (int) $s['total_nodos'], 'con_datos' => (int) $s['con_datos'], 'sin_datos' => (int) $s['sin_datos']];
    }

    /** e.g. «Área: CCTV · Grupo: SITE · Nodo: SITE-153 (#153)»; empty for the general report. */
    public function description(): string
    {
        $parts = [];
        if ($this->area !== null) {
            $parts[] = 'Área: '.($this->area['area'] ?? 'Sin área');
        }
        if ($this->group !== null) {
            $parts[] = 'Grupo: '.($this->group['grupo'] ?? 'Sin grupo');
        }
        if ($this->node !== null) {
            $parts[] = 'Nodo: '.($this->node['nombre'] ?? 'Nodo sin nombre').' (#'.$this->node['node_id'].')';
        }
        $parts[] = match ($this->type) {
            'area' => 'todos sus grupos y nodos',
            'grupo' => 'todos sus nodos',
            default => null,
        };

        return implode(' · ', array_filter($parts));
    }

    /** ASCII part of the file name: "", "area-cctv", "grupo-cctv-site", "nodo-153". */
    public function slug(): string
    {
        return match ($this->type) {
            'general' => '',
            'area' => 'area-'.self::slugText($this->area['area'] ?? 'sin-area'),
            'grupo' => 'grupo-'.self::slugText($this->area['area'] ?? 'sin-area').'-'.self::slugText($this->group['grupo'] ?? 'sin-grupo'),
            'nodo' => 'nodo-'.(int) $this->node['node_id'],
        };
    }

    private static function slugText(string $text): string
    {
        $ascii = strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '-', self::ascii($text)));
        $ascii = trim(substr(trim($ascii, '-'), 0, 40), '-');

        return $ascii === '' ? 'x' : $ascii;
    }

    private static function ascii(string $text): string
    {
        $map = ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
            'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N'];
        $text = strtr($text, $map);
        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
            if (is_string($converted)) {
                $text = $converted;
            }
        }

        return $text;
    }

    /** ["CCTV"] → "CCTV"; [null] → null («Sin área» / «Sin grupo»). */
    private static function label(mixed $raw, string $what): ?string
    {
        $value = is_string($raw) && strlen($raw) <= self::MAX_JSON ? json_decode($raw, true) : false;
        if (! is_array($value) || ! array_is_list($value) || count($value) !== 1 || ! (is_string($value[0]) || $value[0] === null)) {
            throw new InvalidArgumentException("El {$what} no es válido.");
        }

        return $value[0];
    }

    private static function first(array $rows, callable $match): ?array
    {
        foreach ($rows as $row) {
            if ($match($row)) {
                return $row;
            }
        }

        return null;
    }
}
