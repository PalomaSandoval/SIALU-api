<?php

namespace App\Modulos\Integraciones\Orion;

use App\Modulos\Integraciones\Ingesta\IdentidadFuente;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Completa los metadatos verificables de activos ya asociados a Orion. */
final class MetadatosActivosOrion
{
    public function sync(array $rows, bool $persist = false): array
    {
        if (! array_is_list($rows) || ! $rows || count($rows) > 10000) {
            throw new RuntimeException('Lista de nodos Orion inválida.');
        }

        $seen = [];
        foreach ($rows as $row) {
            $node = $row['NodeID'] ?? null;
            if (! is_array($row) || ! is_scalar($node) || ! preg_match('/^[1-9][0-9]*$/', (string) $node)
                || isset($seen[(string) $node])) {
                throw new RuntimeException('NodeID inválido o duplicado en metadatos Orion.');
            }
            $seen[(string) $node] = true;
        }

        $db = DB::connection('sqlsrv');
        $source = IdentidadFuente::id('orion');
        $now = now('UTC')->format('Y-m-d H:i:s.v');
        $owners = $db->table('dbo.catdActivoIdentificadorFuente as i')
            ->join('dbo.catdActivos as a', 'a.IdActivo', '=', 'i.IdActivo')
            ->where('i.IdFuente', $source)->where('i.TipoIdentificador', 'NODE_ID')
            ->where('i.Vigente', 1)->where('a.Vigente', 1)
            ->where(fn ($q) => $q->whereNull('i.FechaInicio')->orWhere('i.FechaInicio', '<=', $now))
            ->where(fn ($q) => $q->whereNull('i.FechaFin')->orWhere('i.FechaFin', '>', $now))
            ->get(['i.ValorIdentificador', 'a.IdActivo', 'a.Hostname', 'a.Responsable', 'a.Descripcion'])
            ->groupBy('ValorIdentificador');

        $report = ['nodos' => count($rows), 'sin_asociacion' => 0, 'ambiguos' => 0,
            'hostname' => 0, 'responsable' => 0, 'descripcion' => 0];
        foreach ($rows as $row) {
            $matches = $owners->get((string) $row['NodeID']);
            if (! $matches || $matches->isEmpty()) {
                $report['sin_asociacion']++;
                continue;
            }
            if ($matches->count() !== 1) {
                $report['ambiguos']++;
                continue;
            }

            $asset = $matches->first();
            $hostname = $this->hostname($row['DNS'] ?? null) ?? $this->hostname($row['SysName'] ?? null);
            $contact = $this->text($row['Contact'] ?? null, 150);
            if ($contact !== null && in_array(mb_strtolower($contact), ['unknown', 'none', 'n/a', 'who@where'], true)) {
                $contact = null;
            }
            $description = $this->text($row['Description'] ?? null, 500);
            if ($description !== null && in_array(mb_strtolower($description), ['unknown', 'none', 'n/a'], true)) {
                $description = null;
            }
            $values = ['Hostname' => $hostname, 'Responsable' => $contact, 'Descripcion' => $description];
            $updates = [];
            foreach ($values as $column => $value) {
                if ($value !== null && $asset->$column === null) {
                    $updates[$column] = $value;
                    $report[mb_strtolower($column)]++;
                }
            }
            if ($persist && $updates) {
                $query = $db->table('dbo.catdActivos')->where('IdActivo', $asset->IdActivo);
                foreach (array_keys($updates) as $column) {
                    $query->whereNull($column);
                }
                $query->update($updates);
            }
        }

        return $report;
    }

    private function hostname(mixed $value): ?string
    {
        $name = $this->text($value, 255);
        // SysName de equipos de red puede contener guiones bajos aunque no sea un nombre DNS.
        return $name !== null && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name) === 1
            && filter_var($name, FILTER_VALIDATE_IP) === false ? $name : null;
    }

    private function text(mixed $value, int $max): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $text = trim($value);
        return $text !== '' && mb_strlen($text) <= $max ? $text : null;
    }
}
