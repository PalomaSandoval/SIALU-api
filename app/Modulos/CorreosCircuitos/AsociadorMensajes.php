<?php

namespace App\Modulos\CorreosCircuitos;

use Illuminate\Database\ConnectionInterface;

/**
 * Asocia un mensaje recibido a un incidente usando solo identificadores, nunca el texto libre:
 *  1. IN_REPLY_TO  — In-Reply-To apunta a un aviso enviado (o a otra respuesta ya asociada);
 *  2. REFERENCIAS  — algún Message-ID de References, del más reciente al más antiguo;
 *  3. HILO_GMAIL   — mismo X-GM-THRID que un aviso enviado o que una respuesta ya asociada;
 *  4. TOKEN_ASUNTO — el asunto conserva "[SIALU INC-nnnnnn]" (clientes que no envían References).
 * El circuito se fija cuando el incidente tiene uno solo; si tiene varios, se consulta por el incidente.
 */
class AsociadorMensajes
{
    /**
     * @param array{in_reply_to:list<string>,references:list<string>,subject:?string} $parsed
     * @return array{IdIncidente:int,IdCorreoSaliente:?int,IdCircuito:?int,MetodoAsociacion:string}|null
     */
    public function associate(ConnectionInterface $db, array $parsed, ?string $threadId): ?array
    {
        foreach ([['IN_REPLY_TO', $parsed['in_reply_to']], ['REFERENCIAS', array_reverse($parsed['references'])]] as [$method, $ids]) {
            foreach ($ids as $id) {
                if (($match = $this->byMessageId($db, $id)) !== null) {
                    return $this->result($db, $match[0], $match[1], $method);
                }
            }
        }
        if ($threadId !== null && $threadId !== '') {
            $out = $db->table('dbo.movdCorreoSaliente')->where('GmailThreadId', $threadId)->orderByDesc('IdCorreoSaliente')->first(['IdIncidente', 'IdCorreoSaliente']);
            if ($out) {
                return $this->result($db, (int) $out->IdIncidente, (int) $out->IdCorreoSaliente, 'HILO_GMAIL');
            }
            $in = $db->table('dbo.movdCorreoEntrante')->where('GmailThreadId', $threadId)->whereNotNull('IdIncidente')
                ->orderByDesc('IdCorreoEntrante')->first(['IdIncidente', 'IdCorreoSaliente']);
            if ($in) {
                return $this->result($db, (int) $in->IdIncidente, $in->IdCorreoSaliente === null ? null : (int) $in->IdCorreoSaliente, 'HILO_GMAIL');
            }
        }
        $incident = CompositorMensajes::incidentFromSubject($parsed['subject'] ?? null);
        if ($incident !== null && $db->table('dbo.movdIncidenteCircuito')->where('IdIncidente', $incident)->exists()) {
            return $this->result($db, $incident, null, 'TOKEN_ASUNTO');
        }

        return null;
    }

    /** @return array{0:int,1:?int}|null */
    private function byMessageId(ConnectionInterface $db, string $id): ?array
    {
        $out = $db->table('dbo.movdCorreoSaliente')->where('MessageId', mb_substr($id, 0, 250))->first(['IdIncidente', 'IdCorreoSaliente']);
        if ($out) {
            return [(int) $out->IdIncidente, (int) $out->IdCorreoSaliente];
        }
        $in = $db->table('dbo.movdCorreoEntrante')->where('MessageIdHash', hash('sha256', $id))->whereNotNull('IdIncidente')
            ->orderByDesc('IdCorreoEntrante')->first(['IdIncidente', 'IdCorreoSaliente']);

        return $in ? [(int) $in->IdIncidente, $in->IdCorreoSaliente === null ? null : (int) $in->IdCorreoSaliente] : null;
    }

    private function result(ConnectionInterface $db, int $incident, ?int $outbound, string $method): array
    {
        $circuits = $db->table('dbo.movdIncidenteCircuitoDetalle')->where('IdIncidente', $incident)->pluck('IdCircuito');

        return [
            'IdIncidente' => $incident, 'IdCorreoSaliente' => $outbound,
            'IdCircuito' => $circuits->count() === 1 ? (int) $circuits[0] : null, 'MetodoAsociacion' => $method,
        ];
    }
}
