<?php

namespace App\Modulos\CorreosCircuitos\Comandos;

use App\Modulos\CorreosCircuitos\ConfiguracionCorreos;
use App\Modulos\CorreosCircuitos\EnvioAvisos;
use App\Modulos\CorreosCircuitos\Imap\ConectorImap;
use App\Modulos\CorreosCircuitos\OcultadorCredenciales;
use App\Modulos\Integraciones\Ingesta\BaseDatosIngesta;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Throwable;

/** Comprueba configuración, tablas y conexiones SMTP/IMAP de enviados sin enviar correos ni mostrar credenciales. */
class VerificarCorreosCircuitosCommand extends Command
{
    protected $signature = 'sialu:circuit-mail:check {--no-smtp} {--no-imap}';

    protected $description = 'Circuitos: verifica configuración, tablas, autenticación SMTP e IMAP de enviados.';

    public function handle(ConfiguracionCorreos $config, EnvioAvisos $mailer, ConectorImap $connector): int
    {
        $ok = true;
        $step = function (string $name, callable $fn) use (&$ok) {
            try {
                $detail = $fn();
                $this->line('<info>OK</info>    '.$name.($detail ? ' — '.OcultadorCredenciales::clean((string) $detail, 600) : ''));
            } catch (Throwable $e) {
                $ok = false;
                $this->line('<error>FALLA</error> '.$name.' — '.class_basename($e).': '.OcultadorCredenciales::clean($e->getMessage(), 400));
            }
        };

        $this->line('Habilitado: '.($config->enabled() ? 'sí' : 'no').'; envío: '.($config->sendEnabled() ? 'sí' : 'no')
            .'; conciliación de enviados: '.($config->reconcileEnabled() ? 'sí' : 'no')
            .'; programador: '.(config('sialu.schedule.circuit_mail.enabled') ? 'sí' : 'no'));
        $step('Configuración', function () use ($config) {
            $start = $config->startAt()->toIso8601String();
            return "desde {$start}; atraso máximo {$config->maxEventLagMinutes()} min; proveedores "
                .($config->providers() ? implode(', ', $config->providers()) : 'todos')
                .'; destinatarios '.implode(', ', $config->recipients())
                .'; remitente @'.substr(strrchr($config->fromAddress(), '@'), 1);
        });
        $step('Tablas de avisos salientes', function () {
            BaseDatosIngesta::verifyConfiguredConnection();
            $db = DB::connection(BaseDatosIngesta::name());
            foreach (['movdIncidenteCircuito', 'movdIncidenteCircuitoDetalle', 'movdCorreoSaliente', 'movdCorreoSalienteIntento'] as $t) {
                if ($db->selectOne('SELECT OBJECT_ID(?, N\'U\') AS id', ['dbo.'.$t])->id === null) {
                    throw new \RuntimeException("Falta dbo.{$t}: aplique scripts/migrate-circuit-mail.php --apply.");
                }
            }
            $pending = $db->table('dbo.movdCorreoSaliente')->whereIn('Estado', ['PENDIENTE', 'REINTENTO', 'INCIERTO'])->count();

            return "avisos pendientes, en reintento o inciertos: {$pending}";
        });
        if (! $this->option('no-smtp')) {
            $step('SMTP (EHLO, STARTTLS y AUTH; sin enviar)', function () use ($mailer, $config) {
                $transport = $mailer->transport();
                if (! $transport instanceof SmtpTransport) {
                    return 'el mailer "'.$config->mailer().'" no es SMTP ('.$transport.')';
                }
                $transport->start();
                $transport->stop();

                return (string) $transport;
            });
        }
        if (! $this->option('no-imap')) {
            $step('IMAP (búsqueda de avisos enviados; solo lectura)', function () use ($config, $connector) {
                $c = $config->imap();
                $client = $connector->connect();
                try {
                    $sent = $client->specialUse('\\Sent');
                    $all = $client->specialUse('\\All');
                    $folders = array_values(array_unique(array_filter([$sent, $all])));
                    if ($folders === []) {
                        throw new \RuntimeException('No hay carpeta de Enviados ni Todos para conciliar avisos.');
                    }
                    $counts = [];
                    foreach ($folders as $folder) {
                        $counts[] = $folder.': '.$client->examine($folder)['exists'].' mensajes';
                    }

                    return "{$c['host']}:{$c['port']} ({$c['encryption']}); ".implode('; ', $counts).'; '
                        .'Gmail X-GM-EXT-1: '.($client->has('X-GM-EXT-1') ? 'sí' : 'no')
                        .'; búsqueda por Message-ID sin leer contenido';
                } finally {
                    $client->logout();
                }
            });
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
