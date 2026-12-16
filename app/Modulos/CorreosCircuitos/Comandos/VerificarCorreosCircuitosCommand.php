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

/** Comprueba configuración, tablas y conexiones SMTP/IMAP sin enviar correos ni mostrar credenciales. */
class VerificarCorreosCircuitosCommand extends Command
{
    protected $signature = 'sialu:circuit-mail:check {--no-smtp} {--no-imap}';

    protected $description = 'Circuitos: verifica configuración, tablas, autenticación SMTP e IMAP (no envía ni modifica el buzón).';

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
            .'; buzón: '.($config->inboxEnabled() ? 'sí' : 'no').'; programador: '.(config('sialu.schedule.circuit_mail.enabled') ? 'sí' : 'no'));
        $step('Configuración', function () use ($config) {
            $start = $config->startAt()->toIso8601String();
            return "desde {$start}; atraso máximo {$config->maxEventLagMinutes()} min; proveedores "
                .($config->providers() ? implode(', ', $config->providers()) : 'todos')
                .'; destinatarios '.implode(', ', $config->recipients())
                .'; remitente @'.substr(strrchr($config->fromAddress(), '@'), 1);
        });
        $step('Tablas (047)', function () {
            BaseDatosIngesta::verifyConfiguredConnection();
            $db = DB::connection(BaseDatosIngesta::name());
            foreach (['movdIncidenteCircuito', 'movdIncidenteCircuitoDetalle', 'movdCorreoSaliente', 'movdCorreoSalienteIntento', 'movdCorreoEntrante', 'movdCorreoBuzon'] as $t) {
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
            $step('IMAP (inicio de sesión y EXAMINE; solo lectura)', function () use ($config, $connector) {
                $c = $config->imap();
                $client = $connector->connect();
                try {
                    $box = $client->examine($c['folder']);
                    $all = $client->specialUse('\\All');
                    $sent = $client->specialUse('\\Sent');

                    return "{$c['host']}:{$c['port']} ({$c['encryption']}); {$c['folder']}: {$box['exists']} mensajes, UIDVALIDITY {$box['uidvalidity']}; "
                        .'Gmail X-GM-EXT-1: '.($client->has('X-GM-EXT-1') ? 'sí' : 'no')
                        .'; carpeta para conciliar envíos: '.($all ?? $sent ?? 'ninguna (no se podrá conciliar)');
                } finally {
                    $client->logout();
                }
            });
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
