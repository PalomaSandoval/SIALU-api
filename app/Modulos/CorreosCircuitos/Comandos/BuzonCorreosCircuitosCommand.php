<?php

namespace App\Modulos\CorreosCircuitos\Comandos;

use App\Modulos\CorreosCircuitos\ConfiguracionCorreos;
use App\Modulos\CorreosCircuitos\OcultadorCredenciales;
use App\Modulos\CorreosCircuitos\ProcesadorBuzon;
use App\Modulos\Integraciones\Ingesta\BaseDatosIngesta;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class BuzonCorreosCircuitosCommand extends Command
{
    protected $signature = 'sialu:circuit-mail:inbox {--limit= : Máximo de mensajes en esta ejecución}';

    protected $description = 'Circuitos: lee el buzón por IMAP (solo lectura) y guarda y asocia las respuestas a los incidentes.';

    public function handle(ConfiguracionCorreos $config, ProcesadorBuzon $inbox): int
    {
        if (! $config->enabled() || ! $config->inboxEnabled()) {
            $this->line('Lectura del buzón deshabilitada (CIRCUIT_MAIL_ENABLED / CIRCUIT_MAIL_INBOX_ENABLED).');

            return self::SUCCESS;
        }
        try {
            BaseDatosIngesta::verifyConfiguredConnection();
            $db = DB::connection(BaseDatosIngesta::name());
            $lock = $db->selectOne("DECLARE @r int; EXEC @r = sys.sp_getapplock @Resource = 'SIALU:circuit-mail:inbox', @LockMode = 'Exclusive', @LockOwner = 'Session', @LockTimeout = 0; SELECT @r AS result");
            if ((int) $lock->result < 0) {
                $this->warn('Otra lectura del buzón está en curso; se omite esta.');

                return self::SUCCESS;
            }
            try {
                $limit = $this->option('limit') === null ? null : (int) $this->option('limit');
                $s = $inbox->run($limit);
                $this->info("Buzón: leídos {$s['leidos']}; guardados {$s['guardados']} (asociados {$s['asociados']}); duplicados {$s['duplicados']}; propios {$s['propios']}; anteriores a la habilitación {$s['anteriores']}; hilos de avisos {$s['hilos']}; asociados por hilo {$s['reasociados']}.");
            } finally {
                $db->statement("EXEC sys.sp_releaseapplock @Resource = 'SIALU:circuit-mail:inbox', @LockOwner = 'Session'");
            }

            return self::SUCCESS;
        } catch (Throwable $e) {
            report($e);
            $this->error('Buzón de circuitos: '.class_basename($e).': '.OcultadorCredenciales::clean($e->getMessage(), 500));

            return self::FAILURE;
        }
    }
}
