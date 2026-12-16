<?php

namespace App\Modulos\CorreosCircuitos;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;

/** HTML de los avisos con el diseño revisado en SIALU-Front/public/emails. */
final class RenderizadorHtmlAvisos
{
    public function __construct(private ConfiguracionCorreos $config) {}

    /** @return list<array{name:string,phones:list<string>,emails:list<string>}> */
    public function contacts(ConnectionInterface $db, int $providerId): array
    {
        $rows = $db->table('dbo.catdContactosProveedor')->where('IdProveedor', $providerId)
            ->where('Vigente', 1)->orderBy('OrdenEscalamiento')->orderBy('IdContacto')
            ->get(['NombreContacto', 'Tipo', 'Valor']);

        return self::groupContactRows($rows);
    }

    /** @param iterable<object> $rows
     *  @return list<array{name:string,phones:list<string>,emails:list<string>}>
     */
    public static function groupContactRows(iterable $rows): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $name = trim((string) $row->NombreContacto);
            $value = trim((string) $row->Valor);
            $type = strtoupper(trim((string) $row->Tipo));
            if ($value === '' || ! in_array($type, ['TELEFONO', 'CORREO'], true)) {
                continue;
            }
            $key = mb_strtolower($name, 'UTF-8');
            $groups[$key] ??= ['name' => $name !== '' ? $name : 'Contacto sin nombre', 'phones' => [], 'emails' => []];
            $field = $type === 'TELEFONO' ? 'phones' : 'emails';
            if (! in_array($value, $groups[$key][$field], true)) {
                $groups[$key][$field][] = $value;
            }
        }

        return array_values($groups);
    }

    /**
     * @param array{node_id:int,down:string,up:?string,circuits:array} $incident
     * @param list<array{name:string,phones:list<string>,emails:list<string>}> $contacts
     */
    public function render(array $incident, string $type, array $contacts = []): string
    {
        $circuits = $incident['circuits'];
        $down = CarbonImmutable::parse($incident['down'], 'UTC');
        $up = $incident['up'] === null ? null : CarbonImmutable::parse($incident['up'], 'UTC');
        $tz = $this->config->timezone();
        $format = fn (CarbonImmutable $date): string => $date->setTimezone($tz)->format('d/m/Y H:i:s').' ('.$tz.')';
        $data = [
            'circuits' => $circuits,
            'nodeId' => $incident['node_id'],
            'nodeLabel' => count($circuits) === 1 ? $circuits[0]['switch'] : 'nodo Orion '.$incident['node_id'],
            'downAt' => $format($down),
            'upAt' => $up === null ? null : $format($up),
            'duration' => $up === null ? null : CompositorMensajes::duration((int) $down->diffInSeconds($up, true)),
            'contacts' => $contacts,
        ];

        return view('emails.bestel.'.($type === 'CAIDA' ? 'caida' : 'recuperacion'), $data)->render();
    }
}
