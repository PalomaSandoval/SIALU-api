<?php

namespace App\Modulos\CorreosCircuitos;

use App\Modulos\Integraciones\Ingesta\BaseDatosIngesta;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Envía los avisos pendientes de movdCorreoSaliente, uno por destinatario.
 *
 * Garantía de un solo aviso: la fila se reclama con un UPDATE condicional (PENDIENTE/REINTENTO → ENVIANDO) y el
 * Message-ID se fija al crearla. Si un envío falla o el proceso muere a medias (ENVIANDO → INCIERTO), antes de volver
 * a enviar se busca ese Message-ID en Enviados (LocalizadorEnviados): si ya está, se marca ENVIADO sin reenviar. Sin
 * conciliación habilitada los reintentos tras un error se envían igual, pero un INCIERTO nunca se reenvía solo (requiere
 * sialu:circuit-mail:retry --force).
 */
class EnvioAvisos
{
    public const TRANSPORT_BINDING = 'circuit-mail.transport';

    private ?TransportInterface $transport = null;

    public function __construct(
        private ConfiguracionCorreos $config,
        private LocalizadorEnviados $locator,
        private DetectorIncidentes $detector,
        private RenderizadorHtmlAvisos $htmlRenderer,
    ) {}

    /** @return array{enviados:int,conciliados:int,errores:int,fallidos:int,omitidos:int,inciertos:int,en_espera:int} */
    public function run(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now('UTC');
        $db = $this->db();
        $stats = ['enviados' => 0, 'conciliados' => 0, 'errores' => 0, 'fallidos' => 0, 'omitidos' => 0, 'inciertos' => 0, 'en_espera' => 0];
        $canReconcile = $this->config->reconcileEnabled();

        // 1. Envíos interrumpidos: no se sabe si el servidor los aceptó.
        $stale = $db->table('dbo.movdCorreoSaliente')->where('Estado', 'ENVIANDO')
            ->where('FechaUltimoIntento', '<', $this->sql($now->subMinutes($this->config->staleSendingMinutes())))->pluck('IdCorreoSaliente');
        foreach ($stale as $id) {
            $db->transaction(function () use ($db, $id) {
                $n = $db->update("UPDATE dbo.movdCorreoSaliente SET Estado = 'INCIERTO', UltimoError = ? WHERE IdCorreoSaliente = ? AND Estado = 'ENVIANDO'",
                    ['El proceso terminó durante el envío; no se sabe si el servidor lo aceptó.', $id]);
                if ($n === 1) {
                    $db->update("UPDATE dbo.movdCorreoSalienteIntento SET Resultado = 'INCIERTO', FechaFin = SYSUTCDATETIME() WHERE IdCorreoSaliente = ? AND Resultado = 'EN_CURSO'", [$id]);
                }
            });
            $stats['inciertos']++;
        }

        try {
            // 2. Inciertos: con conciliación de enviados se verifican; sin ella esperan una decisión manual.
            if ($canReconcile) {
                $uncertain = $db->table('dbo.movdCorreoSaliente')->where('Estado', 'INCIERTO')
                    ->where('FechaUltimoIntento', '<', $this->sql($now->subMinutes(2)))->orderBy('IdCorreoSaliente')
                    ->limit($this->config->batchSize())->get();
                foreach ($uncertain as $row) {
                    $found = $this->lookup($row);
                    if ($found === false) {
                        continue;
                    }
                    if ($found !== null) {
                        $this->markReconciled($db, $row, $found, 'INCIERTO');
                        $stats['conciliados']++;
                    } else {
                        $exhausted = (int) $row->Intentos >= $this->config->maxAttempts();
                        $db->update('UPDATE dbo.movdCorreoSaliente SET Estado = ?, ProximoIntento = ?, UltimoError = ? WHERE IdCorreoSaliente = ? AND Estado = \'INCIERTO\'', [
                            $exhausted ? 'FALLIDO' : 'REINTENTO', $this->sql($now),
                            'No apareció en el buzón tras un envío interrumpido'.($exhausted ? '; intentos agotados.' : '; se reintentará.'), $row->IdCorreoSaliente,
                        ]);
                        $exhausted ? $stats['fallidos']++ : null;
                    }
                }
            }

            if (! $this->config->sendEnabled()) {
                $stats['en_espera'] = $db->table('dbo.movdCorreoSaliente')->whereIn('Estado', ['PENDIENTE', 'REINTENTO'])->count();

                return $stats;
            }

            // 3. Pendientes y reintentos vencidos. Las caídas primero, para que una recuperación nunca llegue antes.
            $due = $db->table('dbo.movdCorreoSaliente as s')
                ->join('dbo.movdIncidenteCircuito as i', 'i.IdIncidente', '=', 's.IdIncidente')
                ->whereIn('s.Estado', ['PENDIENTE', 'REINTENTO'])
                ->where(fn ($q) => $q->whereNull('s.ProximoIntento')->orWhere('s.ProximoIntento', '<=', $this->sql($now)))
                ->orderByRaw("CASE s.Tipo WHEN 'CAIDA' THEN 0 ELSE 1 END")->orderBy('s.IdCorreoSaliente')
                ->limit($this->config->batchSize())->get(['s.*']);
            foreach ($due as $row) {
                // Las filas antiguas pudieron crearse desde contactos del proveedor. Nunca se envían.
                if (! $this->config->allowsRecipient($row->IdContacto === null ? null : (int) $row->IdContacto, (string) $row->Destinatario)) {
                    $db->update("UPDATE dbo.movdCorreoSaliente SET Estado = 'OMITIDO', UltimoError = ? WHERE IdCorreoSaliente = ? AND Estado IN ('PENDIENTE','REINTENTO')",
                        ['Destinatario fuera de CIRCUIT_MAIL_TO; no se envía a contactos del proveedor.', $row->IdCorreoSaliente]);
                    $stats['omitidos']++;

                    continue;
                }
                if ($row->Tipo === 'RECUPERACION') {
                    $down = $db->table('dbo.movdCorreoSaliente')->where('IdCorreoSaliente', $row->IdCorreoCaida)->value('Estado');
                    if (in_array($down, ['FALLIDO', 'OMITIDO'], true)) {
                        $db->update("UPDATE dbo.movdCorreoSaliente SET Estado = 'OMITIDO', UltimoError = ? WHERE IdCorreoSaliente = ? AND Estado IN ('PENDIENTE','REINTENTO')",
                            ['No se envía la recuperación: el aviso de caída a este destinatario no se envió.', $row->IdCorreoSaliente]);
                        $stats['omitidos']++;

                        continue;
                    }
                    if ($down !== 'ENVIADO') {
                        $stats['en_espera']++;

                        continue; // la caída aún está pendiente, en reintento o incierta
                    }
                }
                if ((int) $row->Intentos > 0 && $canReconcile) {
                    $found = $this->lookup($row);
                    if ($found === false) {
                        $stats['en_espera']++;

                        continue; // sin poder consultar el buzón no se arriesga un duplicado
                    }
                    if ($found !== null) {
                        $this->markReconciled($db, $row, $found, $row->Estado);
                        $stats['conciliados']++;

                        continue;
                    }
                }
                $result = $this->sendOne($db, $row, $now);
                $stats[$result]++;
            }

            return $stats;
        } finally {
            $this->locator->close();
        }
    }

    /** @return 'enviados'|'errores'|'fallidos'|'en_espera' */
    private function sendOne(ConnectionInterface $db, object $row, CarbonImmutable $now): string
    {
        if (! $this->config->allowsRecipient($row->IdContacto === null ? null : (int) $row->IdContacto, (string) $row->Destinatario)) {
            throw new \LogicException('Se bloqueó un aviso dirigido fuera de CIRCUIT_MAIL_TO.');
        }
        $claimed = $db->selectOne(
            "UPDATE dbo.movdCorreoSaliente SET Estado = 'ENVIANDO', Intentos = Intentos + 1, FechaUltimoIntento = SYSUTCDATETIME()
             OUTPUT inserted.Intentos AS Intentos
             WHERE IdCorreoSaliente = ? AND Estado IN ('PENDIENTE', 'REINTENTO')",
            [$row->IdCorreoSaliente]
        );
        if (! $claimed) {
            return 'en_espera'; // otro proceso lo tomó
        }
        $attempt = (int) $claimed->Intentos;
        $attemptId = $db->table('dbo.movdCorreoSalienteIntento')->insertGetId([
            'IdCorreoSaliente' => $row->IdCorreoSaliente, 'Numero' => $this->nextAttemptNumber($db, (int) $row->IdCorreoSaliente),
        ], 'IdIntento');
        $to = (string) $row->Destinatario;
        try {
            $sent = $this->transport()->send($this->email($row, $to));
            $reply = $sent instanceof SentMessage ? $this->serverReply($sent) : null;
            $db->transaction(function () use ($db, $row, $attemptId, $to, $reply) {
                $db->update("UPDATE dbo.movdCorreoSaliente SET Estado = 'ENVIADO', FechaEnvio = SYSUTCDATETIME(), EnviadoA = ?, RespuestaServidor = ?, UltimoError = NULL, ProximoIntento = NULL
                              WHERE IdCorreoSaliente = ?", [$to, $reply, $row->IdCorreoSaliente]);
                $db->update("UPDATE dbo.movdCorreoSalienteIntento SET Resultado = 'ENVIADO', FechaFin = SYSUTCDATETIME(), RespuestaServidor = ? WHERE IdIntento = ?", [$reply, $attemptId]);
            });

            return 'enviados';
        } catch (\Throwable $e) {
            $code = (int) $e->getCode();
            $permanent = $e instanceof TransportExceptionInterface && $code >= 550 && $code <= 554;
            $final = $permanent || $attempt >= $this->config->maxAttempts();
            $error = OcultadorCredenciales::clean(class_basename($e).': '.$e->getMessage());
            $db->transaction(function () use ($db, $row, $attemptId, $final, $error, $now, $attempt) {
                $db->update('UPDATE dbo.movdCorreoSaliente SET Estado = ?, UltimoError = ?, ProximoIntento = ? WHERE IdCorreoSaliente = ?', [
                    $final ? 'FALLIDO' : 'REINTENTO', $error,
                    $final ? null : $this->sql($now->addMinutes($this->config->retryDelayMinutes($attempt))), $row->IdCorreoSaliente,
                ]);
                $db->update("UPDATE dbo.movdCorreoSalienteIntento SET Resultado = 'ERROR', FechaFin = SYSUTCDATETIME(), Error = ? WHERE IdIntento = ?", [$error, $attemptId]);
            });
            Log::warning('Aviso de circuito no enviado.', ['correo' => $row->IdCorreoSaliente, 'intento' => $attempt, 'definitivo' => $final, 'error' => $error]);

            return $final ? 'fallidos' : 'errores';
        }
    }

    public function email(object $row, string $to): Email
    {
        $email = (new Email)
            ->from(new Address($this->config->fromAddress(), $this->config->fromName()))
            ->to($to)
            ->subject((string) $row->Asunto)
            ->text((string) $row->Cuerpo, 'utf-8');
        $html = $row->CuerpoHtml ?? null;
        if ($html === null) { // aviso creado antes de la migración 048
            $incident = $this->detector->incident($this->db(), (int) $row->IdIncidente);
            $contacts = $row->Tipo === 'CAIDA' ? $incident['contacts'] : [];
            $html = $this->htmlRenderer->render($incident, (string) $row->Tipo, $contacts);
        }
        $email->html($html, 'utf-8')
            ->embedFromPath(resource_path('reports/assets/logo-uach.jpg'), 'uach-logo', 'image/jpeg')
            ->embedFromPath(resource_path('reports/assets/logo-cert.jpg'), 'cert-logo', 'image/jpeg');
        $headers = $email->getHeaders();
        $headers->addIdHeader('Message-ID', (string) $row->MessageId);
        if ($row->InReplyTo) {
            $headers->addIdHeader('In-Reply-To', (string) $row->InReplyTo);
            $headers->addIdHeader('References', [(string) $row->InReplyTo]);
        }
        $headers->addTextHeader('X-SIALU-Aviso', (string) $row->Tipo);
        // RFC 3834: evita respuestas automáticas (fuera de oficina); las personas pueden responder normalmente.
        $headers->addTextHeader('Auto-Submitted', 'auto-generated');

        return $email;
    }

    /** null si el Message-ID no está en el buzón, false si no se pudo consultar. */
    private function lookup(object $row): array|null|false
    {
        try {
            return $this->locator->find((string) $row->MessageId);
        } catch (\Throwable $e) {
            Log::warning('No se pudo conciliar un aviso con el buzón; se reintentará después.', ['correo' => $row->IdCorreoSaliente, 'error' => OcultadorCredenciales::clean($e->getMessage())]);

            return false;
        }
    }

    private function markReconciled(ConnectionInterface $db, object $row, array $found, string $fromState): void
    {
        $db->transaction(function () use ($db, $row, $found, $fromState) {
            $n = $db->update("UPDATE dbo.movdCorreoSaliente SET Estado = 'ENVIADO', FechaEnvio = COALESCE(FechaUltimoIntento, SYSUTCDATETIME()),
                                     GmailMsgId = COALESCE(GmailMsgId, ?), GmailThreadId = COALESCE(GmailThreadId, ?), UltimoError = NULL, ProximoIntento = NULL,
                                     EnviadoA = COALESCE(EnviadoA, ?)
                              WHERE IdCorreoSaliente = ? AND Estado = ?",
                [$found['gm_msgid'], $found['gm_thrid'], $row->Destinatario, $row->IdCorreoSaliente, $fromState]);
            if ($n === 1) {
                $db->table('dbo.movdCorreoSalienteIntento')->insert([
                    'IdCorreoSaliente' => $row->IdCorreoSaliente, 'Numero' => $this->nextAttemptNumber($db, (int) $row->IdCorreoSaliente),
                    'FechaFin' => now('UTC')->format('Y-m-d H:i:s.v'), 'Resultado' => 'CONCILIADO',
                    'RespuestaServidor' => 'El Message-ID ya estaba en el buzón; no se reenvió.',
                ]);
            }
        });
    }

    private function nextAttemptNumber(ConnectionInterface $db, int $id): int
    {
        return (int) $db->table('dbo.movdCorreoSalienteIntento')->where('IdCorreoSaliente', $id)->max('Numero') + 1;
    }

    /** Solo la línea "250 …" que el servidor devolvió al aceptar el mensaje (la depuración trae también AUTH). */
    private function serverReply(SentMessage $sent): ?string
    {
        $lines = preg_grep('/^< 250[ -]/', preg_split('/\r?\n/', $sent->getDebug()) ?: []);
        $last = $lines ? end($lines) : null;

        return $last === null ? null : OcultadorCredenciales::clean(substr($last, 2), 500);
    }

    public function transport(): TransportInterface
    {
        if ($this->transport !== null) {
            return $this->transport;
        }
        if (app()->bound(self::TRANSPORT_BINDING)) {
            return $this->transport = app(self::TRANSPORT_BINDING);
        }
        $mailer = $this->config->mailer();
        if (config("mail.mailers.{$mailer}.transport") === 'smtp') {
            config(["mail.mailers.{$mailer}.timeout" => $this->config->smtpTimeout()]);
        }

        return $this->transport = app('mail.manager')->mailer($mailer)->getSymfonyTransport();
    }

    private function sql(CarbonImmutable $t): string
    {
        return $t->utc()->format('Y-m-d H:i:s.v');
    }

    protected function db(): ConnectionInterface
    {
        return DB::connection(BaseDatosIngesta::name());
    }
}
