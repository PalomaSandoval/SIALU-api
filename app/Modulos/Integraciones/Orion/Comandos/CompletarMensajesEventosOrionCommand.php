<?php

namespace App\Modulos\Integraciones\Orion\Comandos;

use App\Modulos\Integraciones\Ingesta\BaseDatosIngesta;
use App\Modulos\Integraciones\Ingesta\IdentidadFuente;
use App\Modulos\Integraciones\Orion\ClienteOrion;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class CompletarMensajesEventosOrionCommand extends Command
{
    protected $signature = 'sialu:orion-event-messages {--persist : Guarda los mensajes faltantes}';
    protected $description = 'Completa la descripción histórica de eventos Orion DOWN/UP';

    public function handle(ClienteOrion $orion): int
    {
        try {
            BaseDatosIngesta::verifyConfiguredConnection();
            $source = IdentidadFuente::id('orion');
            $db = DB::connection('sqlsrv');
            $events = $db->table('dbo.movdEventos')->where('IdFuente', $source)->whereNull('Descripcion')
                ->get(['IdEvento', 'IdOrigenExterno']);
            $found = $stored = 0;
            foreach ($events->chunk(100) as $chunk) {
                $ids = [];
                foreach ($chunk as $event) {
                    $id = (string) $event->IdOrigenExterno;
                    if (! preg_match('/^[1-9][0-9]{0,9}$/', $id) || (int) $id > 2147483647) {
                        throw new RuntimeException('IdOrigenExterno de Orion inválido.');
                    }
                    $ids[$id] = (int) $event->IdEvento;
                }
                $rows = $orion->query('SELECT e.EventID, e.Message FROM Orion.Events e WHERE e.EventID IN ('.implode(',', array_keys($ids)).')');
                foreach ($rows as $row) {
                    $id = (string) ($row['EventID'] ?? '');
                    if (! isset($ids[$id]) || ! is_string($row['Message'] ?? null)) {
                        continue;
                    }
                    $message = trim($row['Message']);
                    if ($message === '' || strlen(mb_convert_encoding($message, 'UTF-16LE', 'UTF-8')) / 2 > 1000) {
                        continue;
                    }
                    $found++;
                    if ($this->option('persist')) {
                        $stored += $db->table('dbo.movdEventos')->where('IdEvento', $ids[$id])
                            ->where('IdFuente', $source)->whereNull('Descripcion')->update(['Descripcion' => $message]);
                    }
                }
            }
            $this->line(json_encode(['pendientes' => $events->count(), 'mensajes_disponibles' => $found,
                'guardados' => $stored], JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('No se completó el historial de mensajes Orion: '.class_basename($e));
            return self::FAILURE;
        }
    }
}
