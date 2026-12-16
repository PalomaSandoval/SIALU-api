<?php

namespace App\Modulos\Catalogos\Circuitos;

use App\Modulos\Integraciones\Orion\ClienteOrion;
use App\Modulos\Monitoreo\Disponibilidad\CalculadoraDisponibilidadArea;

/**
 * The Orion nodes a circuit may be linked to: any node with a caption (it becomes the circuit's switch), of any area
 * (Department) and group (City). Area and group are returned so the form can narrow the choice area → group → node;
 * spellings that differ only in case or surrounding spaces are one area or group, as in the availability reports.
 */
class NodosCircuitosService
{
    private const NODES = 'SELECT n.NodeID, n.Caption, n.CustomProperties.Department AS Department, n.CustomProperties.City AS City FROM Orion.Nodes n';

    public function __construct(private ClienteOrion $orion) {}

    /**
     * @return list<array{node_id:int, nombre:string, area:?string, grupo:?string}> nodes with a caption, by name then NodeID.
     *     area / grupo are null when Orion has no value.
     */
    public function nodes(): array
    {
        $nodes = array_values(array_filter($this->rows($this->orion->query(self::NODES)), fn ($node) => $node['nombre'] !== ''));
        // One spelling per area and per group (the most frequent, as the availability reports show it).
        foreach (['area', 'grupo'] as $field) {
            $counts = [];
            foreach ($nodes as $node) {
                [$key, $label] = CalculadoraDisponibilidadArea::group($node[$field]);
                if ($label !== null) $counts[$key][$label] = ($counts[$key][$label] ?? 0) + 1;
            }
            $labels = array_map([CalculadoraDisponibilidadArea::class, 'label'], $counts);
            foreach ($nodes as &$node) $node[$field] = $labels[CalculadoraDisponibilidadArea::group($node[$field])[0]] ?? null;
            unset($node);
        }
        usort($nodes, fn ($a, $b) => strnatcasecmp($a['nombre'], $b['nombre']) ?: $a['node_id'] <=> $b['node_id']);
        return $nodes;
    }

    /** @return array{node_id:int, nombre:string, area:?string, grupo:?string}|null the node when it exists in Orion (caption may be ''). */
    public function node(int $nodeId): ?array
    {
        foreach ($this->rows($this->orion->query(self::NODES.' WHERE n.NodeID = '.$nodeId)) as $node) {
            if ($node['node_id'] === $nodeId) return $node;
        }
        return null;
    }

    private function rows(iterable $rows): array
    {
        $text = fn (mixed $value) => is_string($value) && trim($value) !== '' ? trim($value) : null;
        $nodes = [];
        foreach ($rows as $row) {
            $id = is_array($row) ? filter_var($row['NodeID'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
            if ($id === false) continue;
            $nodes[] = ['node_id' => $id, 'nombre' => trim((string) ($row['Caption'] ?? '')),
                'area' => $text($row['Department'] ?? null), 'grupo' => $text($row['City'] ?? null)];
        }
        return $nodes;
    }
}
