<?php

namespace App\Modulos\CorreosCircuitos\Comandos;

use App\Modulos\CorreosCircuitos\ConfiguracionCorreos;
use App\Modulos\CorreosCircuitos\DetectorIncidentes;
use App\Modulos\CorreosCircuitos\EnvioAvisos;
use App\Modulos\CorreosCircuitos\OcultadorCredenciales;
use App\Modulos\Integraciones\Ingesta\BaseDatosIngesta;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class NotificarCorreosCircuitosCommand extends Command
{
    protected $signature = 'sialu:circuit-mail:notify {--detect-only : Solo crea incidentes y avisos pendientes} {--send-only : Solo envía lo pendiente}';

    protected $description = 'Circuitos: genera y envía avisos de caída y recuperación a partir de movdDisponibilidad (no toca la ingesta).';

    public function handle(ConfiguracionCorreos $config, DetectorIncidentes $detector, EnvioAvisos $mailer): int
    {
        if (! $config->enabled()) {
            $this->line('Correos de circuitos deshabilitados (CIRCUIT_MAIL_ENABLED).');

            return self::SUCCESS;
        }
        try {
            BaseDatosIngesta::verifyConfiguredConnection();
            $config->startAt();
            $db = DB::connection(BaseDatosIngesta::name());
            // Excluye ejecuciones simultáneas (programador + manual); se libera al cerrar la sesión.
            $lock = $db->selectOne("DECLARE @r int; EXEC @r = sys.sp_getapplock @Resource = 'SIALU:circuit-mail:notify', @LockMode = 'Exclusive', @LockOwner = 'Session', @LockTimeout = 0; SELECT @r AS result");
            if ((int) $lock->result < 0) {
                $this->warn('Otra ejecución de avisos está en curso; se omite esta.');

                return self::SUCCESS;
            }
            try {
                if (! $this->option('send-only')) {
                    $d = $detector->detect();
                    $this->info("Detección: incidentes {$d['incidents']}; avisos de caída {$d['caida']}; recuperaciones {$d['recuperacion']}; omitidos {$d['omitidos']}; sin destinatarios {$d['sin_destinatarios']}.");
                }
                if (! $this->option('detect-only')) {
                    if (! $config->sendEnabled()) {
                        $this->line('Envío deshabilitado (CIRCUIT_MAIL_SEND_ENABLED): los avisos quedan PENDIENTE.');
                    }
                    $s = $mailer->run();
                    $this->info("Envío: enviados {$s['enviados']}; conciliados {$s['conciliados']}; con error (se reintentarán) {$s['errores']}; fallidos {$s['fallidos']}; omitidos {$s['omitidos']}; inciertos {$s['inciertos']}; en espera {$s['en_espera']}.");
                }
            } finally {
                $db->statement("EXEC sys.sp_releaseapplock @Resource = 'SIALU:circuit-mail:notify', @LockOwner = 'Session'");
            }

            return self::SUCCESS;
        } catch (Throwable $e) {
            report($e);
            $this->error('Avisos de circuitos: '.class_basename($e).': '.OcultadorCredenciales::clean($e->getMessage(), 500));

            return self::FAILURE;
        }
    }
}
