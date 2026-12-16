<?php

namespace App\Modulos\CorreosCircuitos\Comandos;

use App\Modulos\CorreosCircuitos\CompositorMensajes;
use App\Modulos\Integraciones\Ingesta\BaseDatosIngesta;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Consulta de auditoría: incidentes recientes, o el detalle de uno con sus avisos, intentos y respuestas. */
class EstadoCorreosCircuitosCommand extends Command
{
    protected $signature = 'sialu:circuit-mail:status {--incident= : IdIncidente para ver el detalle} {--limit=20} {--unassociated : Mensajes recibidos sin asociar}';

    protected $description = 'Circuitos: estado de incidentes, avisos y respuestas recibidas (solo lectura).';

    public function handle(): int
    {
        $db = DB::connection(BaseDatosIngesta::name());
        $limit = max(1, min(500, (int) $this->option('limit')));
        if ($this->option('unassociated')) {
            $rows = $db->table('dbo.movdCorreoEntrante')->whereNull('IdIncidente')->orderByDesc('IdCorreoEntrante')->limit($limit)
                ->get(['IdCorreoEntrante', 'FechaRecepcion', 'Remitente', 'Asunto', 'EsAutomatico']);
            $this->table(['Id', 'Recibido (UTC)', 'Remitente', 'Asunto', 'Automático'], $rows->map(fn ($r) => [
                $r->IdCorreoEntrante, $r->FechaRecepcion, $r->Remitente, mb_strimwidth((string) $r->Asunto, 0, 70, '…'), $r->EsAutomatico ? 'sí' : '',
            ]));

            return self::SUCCESS;
        }
        if ($this->option('incident') === null) {
            $rows = $db->select(
                "SELECT TOP ({$limit}) i.IdIncidente, i.NodeID, i.Proveedor, i.FechaDown, i.FechaUp, i.EsEnsayo,
                        (SELECT STRING_AGG(d.CID, ', ') FROM dbo.movdIncidenteCircuitoDetalle d WHERE d.IdIncidente = i.IdIncidente) AS CIDs,
                        (SELECT STRING_AGG(CONCAT(s.Tipo, ':', s.Estado), ' ') FROM dbo.movdCorreoSaliente s WHERE s.IdIncidente = i.IdIncidente) AS Avisos,
                        (SELECT COUNT(*) FROM dbo.movdCorreoEntrante e WHERE e.IdIncidente = i.IdIncidente) AS Respuestas
                   FROM dbo.movdIncidenteCircuito i ORDER BY i.IdIncidente DESC");
            $this->table(['Incidente', 'NodeID', 'CID', 'Proveedor', 'Caída (UTC)', 'Recuperación (UTC)', 'Avisos', 'Respuestas'], array_map(fn ($r) => [
                CompositorMensajes::token((int) $r->IdIncidente).($r->EsEnsayo ? ' (ensayo)' : ''), $r->NodeID, $r->CIDs, $r->Proveedor,
                $r->FechaDown, $r->FechaUp ?? '—', $r->Avisos, $r->Respuestas,
            ], $rows));

            return self::SUCCESS;
        }
        $id = (int) $this->option('incident');
        $i = $db->table('dbo.movdIncidenteCircuito')->where('IdIncidente', $id)->first();
        if (! $i) {
            $this->error('No existe ese incidente.');

            return self::FAILURE;
        }
        $this->line(CompositorMensajes::token($id)." · NodeID {$i->NodeID} · {$i->Proveedor} · intervalo ".($i->IdDisponibilidad ?? 'ensayo')
            ." · caída {$i->FechaDown} UTC · recuperación ".($i->FechaUp ?? '—'));
        $this->table(['Id', 'Tipo', 'Destinatario', 'Enviado a', 'Estado', 'Intentos', 'Envío (UTC)', 'Último error'],
            $db->table('dbo.movdCorreoSaliente')->where('IdIncidente', $id)->orderBy('IdCorreoSaliente')->get()->map(fn ($s) => [
                $s->IdCorreoSaliente, $s->Tipo, $s->Destinatario, $s->EnviadoA, $s->Estado, $s->Intentos, $s->FechaEnvio, mb_strimwidth((string) $s->UltimoError, 0, 60, '…'),
            ]));
        foreach ($db->table('dbo.movdCorreoEntrante')->where('IdIncidente', $id)->orderBy('FechaRecepcion')->get() as $e) {
            $this->line(str_repeat('─', 60));
            $this->line("Respuesta {$e->IdCorreoEntrante} · {$e->FechaRecepcion} UTC · {$e->Remitente} · asociada por {$e->MetodoAsociacion}".($e->EsAutomatico ? ' · automática' : ''));
            $this->line('Asunto: '.$e->Asunto);
            $this->line(mb_strimwidth((string) $e->CuerpoTexto, 0, 1500, '…'));
        }

        return self::SUCCESS;
    }
}
