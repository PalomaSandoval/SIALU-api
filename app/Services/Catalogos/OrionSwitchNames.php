<?php

namespace App\Services\Catalogos;

use App\Integrations\Orion\OrionClient;

/**
 * Switch captions in Orion, and the nodes a circuit may be linked to: area CERT (Department) and group WAN (City),
 * compared ignoring case and surrounding spaces, as the availability reports group them.
 */
class OrionSwitchNames
{
    public const AREA = 'CERT';
    public const GROUP = 'WAN';
    private const NODES = 'SELECT n.NodeID, n.Caption, n.CustomProperties.Department AS Department, n.CustomProperties.City AS City FROM Orion.Nodes n';

    public function __construct(private OrionClient $orion) {}

    public function forNode(int $nodeId): ?string
    {
        $rows = $this->orion->query('SELECT n.NodeID, n.Caption FROM Orion.Nodes n WHERE n.NodeID = '.$nodeId);
        foreach ($rows as $row) {
            if ((int) ($row['NodeID'] ?? 0) === $nodeId) {
                $name = trim((string) ($row['Caption'] ?? ''));
                return $name !== '' ? $name : null;
            }
        }
        return null;
    }

    /** @return list<array{node_id:int, nombre:string}> CERT/WAN nodes with a caption (it becomes the circuit's switch), by name then NodeID. */
    public function certWanNodes(): array
    {
        $nodes = array_values(array_filter($this->certWan($this->orion->query(self::NODES)), fn ($node) => $node['nombre'] !== ''));
        usort($nodes, fn ($a, $b) => strnatcasecmp($a['nombre'], $b['nombre']) ?: $a['node_id'] <=> $b['node_id']);
        return $nodes;
    }

    /** @return array{node_id:int, nombre:string}|null the node when it exists in Orion and belongs to CERT/WAN. */
    public function certWanNode(int $nodeId): ?array
    {
        foreach ($this->certWan($this->orion->query(self::NODES.' WHERE n.NodeID = '.$nodeId)) as $node) {
            if ($node['node_id'] === $nodeId) return $node;
        }
        return null;
    }

    private function certWan(iterable $rows): array
    {
        $is = fn (mixed $value, string $expected) => is_string($value) && mb_strtolower(trim($value)) === mb_strtolower($expected);
        $nodes = [];
        foreach ($rows as $row) {
            $id = is_array($row) ? filter_var($row['NodeID'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
            if ($id === false || ! $is($row['Department'] ?? null, self::AREA) || ! $is($row['City'] ?? null, self::GROUP)) continue;
            $nodes[] = ['node_id' => $id, 'nombre' => trim((string) ($row['Caption'] ?? ''))];
        }
        return $nodes;
    }
}
