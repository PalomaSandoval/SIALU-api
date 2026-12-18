<?php

namespace App\Modulos\CorreosCircuitos;

use Carbon\CarbonImmutable;

/** Asunto y cuerpo (texto plano) de los avisos. */
final class CompositorMensajes
{
    public function __construct(private ConfiguracionCorreos $config) {}

    public static function token(int $incidentId): string
    {
        return 'INC-'.str_pad((string) $incidentId, 6, '0', STR_PAD_LEFT);
    }

    /**
     * @param array{id:int,node_id:int,provider:string,down:string,up:?string,circuits:list<array{cid:string,enlace:string,switch:string,capacidad:?int}>} $incident
     * @return array{subject:string,body:string}
     */
    public function compose(array $incident, string $type): array
    {
        $cids = implode(', ', array_map(fn ($c) => $c['cid'], $incident['circuits'])) ?: 'sin CID';
        $links = implode(', ', array_unique(array_map(fn ($c) => $c['enlace'], $incident['circuits'])));
        $down = CarbonImmutable::parse($incident['down'], 'UTC');
        $what = $type === 'CAIDA' ? 'Caída' : 'Recuperación';
        $subject = mb_substr("{$what} de enlace {$links} con CID {$cids}", 0, 300);

        $lines = [];
        if ($type === 'CAIDA') {
            $lines[] = count($incident['circuits']) > 1
                ? 'Se detectó una interrupción en el nodo asociado a los siguientes circuitos:'
                : 'Se detectó una interrupción en el circuito que se detalla a continuación:';
        } else {
            $lines[] = 'El nodo reportado anteriormente volvió a estar disponible:';
        }
        foreach ($incident['circuits'] as $c) {
            $lines[] = '';
            $lines[] = self::row('CID', $c['cid']);
            $lines[] = self::row('Enlace', $c['enlace']);
            $lines[] = self::row('Switch', $c['switch']);
            if (! empty($c['nombre_responsable'])) $lines[] = self::row('Nombre de responsable', $c['nombre_responsable']);
            if (! empty($c['direccion'])) $lines[] = self::row('Dirección', $c['direccion']);
            if ($c['capacidad'] !== null) {
                $lines[] = self::row('Capacidad', $c['capacidad'].' Mbps');
            }
        }
        $lines[] = '';
        $lines[] = self::row('Proveedor', $incident['provider']);
        $lines[] = self::row('Hora de caída', $this->time($down));
        if ($type === 'RECUPERACION' && $incident['up'] !== null) {
            $up = CarbonImmutable::parse($incident['up'], 'UTC');
            $lines[] = self::row('Hora de recuperación', $this->time($up));
            $lines[] = self::row('Duración', self::duration((int) $down->diffInSeconds($up, true)));
        }
        if ($type === 'CAIDA' && ! empty($incident['contacts'])) {
            $lines[] = '';
            $lines[] = 'Datos de contacto:';
            foreach ($incident['contacts'] as $contact) {
                $lines[] = '  '.$contact['name'];
                foreach ($contact['phones'] as $phone) $lines[] = self::row('Teléfono', $phone);
                foreach ($contact['emails'] as $email) $lines[] = self::row('Correo', $email);
            }
        }
        $lines[] = '';
        $lines[] = 'CERT UACH';

        return ['subject' => $subject, 'body' => implode("\r\n", $lines)."\r\n"];
    }

    private static function row(string $label, string $value): string
    {
        return '  '.$label.':'.str_repeat(' ', max(1, 23 - mb_strlen($label))).$value;
    }

    public function time(CarbonImmutable $utc): string
    {
        $tz = $this->config->timezone();
        $local = $utc->setTimezone($tz);

        return $local->format('d/m/Y H:i:s').' ('.$tz.', UTC'.$local->format('P').')';
    }

    public static function duration(int $seconds): string
    {
        $d = intdiv($seconds, 86400);
        $h = intdiv($seconds % 86400, 3600);
        $m = intdiv($seconds % 3600, 60);
        $s = $seconds % 60;
        $parts = [];
        if ($d) {
            $parts[] = $d.' d';
        }
        if ($d || $h) {
            $parts[] = $h.' h';
        }
        if ($d || $h || $m) {
            $parts[] = $m.' min';
        }
        $parts[] = $s.' s';

        return implode(' ', $parts);
    }
}
