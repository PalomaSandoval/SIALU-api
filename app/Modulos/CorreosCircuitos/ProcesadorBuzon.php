<?php

namespace App\Modulos\CorreosCircuitos;

use App\Modulos\CorreosCircuitos\Imap\ClienteImap;
use App\Modulos\CorreosCircuitos\Imap\ConectorImap;
use App\Modulos\CorreosCircuitos\Mime\AnalizadorMensajeMime;
use App\Modulos\Integraciones\Ingesta\BaseDatosIngesta;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use PDO;

/**
 * Lee el buzón por IMAP (EXAMINE + BODY.PEEK: no marca como leído, no mueve ni borra) y guarda cada mensaje nuevo en
 * movdCorreoEntrante con su asociación al incidente. El avance (UIDVALIDITY + último UID) se guarda en la misma
 * transacción que el mensaje, así que una interrupción no pierde ni duplica mensajes. El contenido se conserva tal
 * cual para consulta: no se interpreta ni dispara ninguna acción.
 */
class ProcesadorBuzon
{
    public function __construct(
        private ConfiguracionCorreos $config,
        private ConectorImap $connector,
        private AnalizadorMensajeMime $parser,
        private AsociadorMensajes $associator,
        private LocalizadorEnviados $locator,
    ) {}

    /** @return array{leidos:int,guardados:int,asociados:int,duplicados:int,propios:int,anteriores:int,hilos:int,reasociados:int} */
    public function run(?int $limit = null): array
    {
        $c = $this->config->imap();
        $limit = max(1, min(1000, $limit ?? $c['max_messages']));
        $account = strtolower($c['username']);
        $folder = $c['folder'];
        $start = $this->config->startAt();
        $db = $this->db();
        $stats = ['leidos' => 0, 'guardados' => 0, 'asociados' => 0, 'duplicados' => 0, 'propios' => 0, 'anteriores' => 0, 'hilos' => 0, 'reasociados' => 0];

        $client = $this->connector->connect();
        try {
            $box = $client->examine($folder);
            $cursor = $db->table('dbo.movdCorreoBuzon')->where('Cuenta', $account)->where('Carpeta', $folder)->first();
            $initial = ! $cursor || (int) $cursor->UidValidity !== $box['uidvalidity'];
            $last = $initial ? 0 : (int) $cursor->UltimoUid;
            // Primera lectura (o UIDVALIDITY nueva): solo desde la fecha de habilitación; la deduplicación por Sha256
            // evita repetir mensajes ya guardados con la UIDVALIDITY anterior.
            $uids = $initial
                ? $client->uidSearch('SINCE '.$start->format('j-M-Y'))
                : $client->uidSearch('UID '.($last + 1).':*');
            $uids = array_slice(array_values(array_filter($uids, fn ($u) => $u > $last)), 0, $limit);
            if ($uids === [] && $initial) {
                $this->saveCursor($db, $account, $folder, $box['uidvalidity'], max(0, (int) ($box['uidnext'] ?? 1) - 1));
            }
            foreach ($uids as $uid) {
                $stats['leidos']++;
                $outcome = $this->processOne($db, $client, $account, $folder, $box['uidvalidity'], $uid, $start, $c['max_message_bytes']);
                $stats[$outcome]++;
                if ($outcome === 'guardados' && $this->lastAssociated) {
                    $stats['asociados']++;
                }
            }
            $db->table('dbo.movdCorreoBuzon')->where('Cuenta', $account)->where('Carpeta', $folder)
                ->update(['FechaUltimaLectura' => now('UTC')->format('Y-m-d H:i:s.v'), 'UltimoError' => null, 'FechaUltimoError' => null]);

            // Identificadores de hilo de Gmail de los avisos enviados, y respuestas que solo se pueden asociar por hilo.
            if ($client->has('X-GM-EXT-1')) {
                $this->locator->useClient($client);
                $stats['hilos'] = $this->syncSentThreads($db);
                $stats['reasociados'] = $this->associateByThread($db);
            }
        } catch (\Throwable $e) {
            $db->table('dbo.movdCorreoBuzon')->where('Cuenta', $account)->where('Carpeta', $folder)
                ->update(['UltimoError' => OcultadorCredenciales::clean($e->getMessage()), 'FechaUltimoError' => now('UTC')->format('Y-m-d H:i:s.v')]);
            throw $e;
        } finally {
            $client->logout();
        }

        return $stats;
    }

    private bool $lastAssociated = false;

    /** @return 'guardados'|'duplicados'|'propios'|'anteriores' */
    private function processOne(ConnectionInterface $db, ClienteImap $client, string $account, string $folder, int $validity, int $uid, CarbonImmutable $start, int $maxBytes): string
    {
        $this->lastAssociated = false;
        $meta = $client->fetchMeta($uid);
        if ($meta === null) { // borrado entre SEARCH y FETCH
            $this->saveCursor($db, $account, $folder, $validity, $uid);

            return 'anteriores';
        }
        $received = self::internalDate($meta['internaldate']) ?? CarbonImmutable::now('UTC');
        if ($received < $start) {
            $this->saveCursor($db, $account, $folder, $validity, $uid);

            return 'anteriores';
        }
        $truncated = $meta['size'] > $maxBytes;
        $raw = $client->fetchBody($uid, $truncated ? 'HEADER' : '') ?? '';
        $parsed = $truncated ? $this->parser->parseHeadersOnly($raw) : $this->parser->parse($raw);
        $sha = $truncated ? null : hash('sha256', $raw);

        return $db->transaction(function () use ($db, $account, $folder, $validity, $uid, $meta, $received, $truncated, $raw, $parsed, $sha) {
            $outcome = 'guardados';
            if ($parsed['message_id'] !== null && $db->table('dbo.movdCorreoSaliente')->where('MessageId', mb_substr($parsed['message_id'], 0, 250))->exists()) {
                $outcome = 'propios'; // copia de un aviso propio (p. ej. redirigido a esta misma cuenta)
            } elseif ($sha !== null && $db->table('dbo.movdCorreoEntrante')->where('Cuenta', $account)->where('Sha256', $sha)->exists()) {
                $outcome = 'duplicados';
            } elseif ($db->table('dbo.movdCorreoEntrante')->where(['Cuenta' => $account, 'Carpeta' => $folder, 'UidValidity' => $validity, 'Uid' => $uid])->exists()) {
                $outcome = 'duplicados';
            }
            if ($outcome === 'guardados') {
                $link = $this->associator->associate($db, $parsed, $meta['gm_thrid']);
                $this->lastAssociated = $link !== null;
                $json = fn (array $list) => $list === [] ? null : json_encode($list, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                $id = $db->table('dbo.movdCorreoEntrante')->insertGetId([
                    'Cuenta' => $account, 'Carpeta' => $folder, 'UidValidity' => $validity, 'Uid' => $uid,
                    'GmailMsgId' => $meta['gm_msgid'], 'GmailThreadId' => $meta['gm_thrid'],
                    'MessageId' => $parsed['message_id'] === null ? null : mb_substr($parsed['message_id'], 0, 998),
                    'MessageIdHash' => $parsed['message_id'] === null ? null : hash('sha256', $parsed['message_id']),
                    'InReplyTo' => $parsed['in_reply_to'] === [] ? null : mb_substr(implode(' ', $parsed['in_reply_to']), 0, 998),
                    'Referencias' => $parsed['references'] === [] ? null : implode(' ', $parsed['references']),
                    'Remitente' => $parsed['from'] === null ? null : mb_substr($parsed['from']['address'], 0, 320),
                    'RemitenteNombre' => $parsed['from']['name'] ?? null ? mb_substr($parsed['from']['name'], 0, 300) : null,
                    'Para' => $json($parsed['to']), 'Cc' => $json($parsed['cc']), 'ResponderA' => $json($parsed['reply_to']),
                    'Asunto' => $parsed['subject'] === null ? null : mb_substr($parsed['subject'], 0, 1000),
                    'FechaMensaje' => $parsed['date']?->format('Y-m-d H:i:s.v'),
                    'FechaRecepcion' => $received->format('Y-m-d H:i:s.v'),
                    'Encabezados' => $parsed['headers_raw'], 'CuerpoTexto' => $parsed['text'], 'CuerpoHtml' => $parsed['html'],
                    'Adjuntos' => $json($parsed['attachments']),
                    'TamanoBytes' => min(2147483647, max($meta['size'], strlen($raw))), 'Sha256' => $sha, 'Truncado' => $truncated ? 1 : 0,
                    'EsAutomatico' => $parsed['automatic'] ? 1 : 0,
                    'IdIncidente' => $link['IdIncidente'] ?? null, 'IdCorreoSaliente' => $link['IdCorreoSaliente'] ?? null,
                    'IdCircuito' => $link['IdCircuito'] ?? null, 'MetodoAsociacion' => $link['MetodoAsociacion'] ?? null,
                    'FechaAsociacion' => $link ? now('UTC')->format('Y-m-d H:i:s.v') : null,
                ], 'IdCorreoEntrante');
                if (! $truncated && $raw !== '') {
                    $stmt = $db->getPdo()->prepare('UPDATE dbo.movdCorreoEntrante SET FuenteCruda = ? WHERE IdCorreoEntrante = ?');
                    $stmt->bindParam(1, $raw, PDO::PARAM_LOB, 0, PDO::SQLSRV_ENCODING_BINARY);
                    $stmt->bindValue(2, (int) $id, PDO::PARAM_INT);
                    $stmt->execute();
                }
            }
            $this->saveCursor($db, $account, $folder, $validity, $uid);

            return $outcome;
        });
    }

    private function syncSentThreads(ConnectionInterface $db): int
    {
        $rows = $db->table('dbo.movdCorreoSaliente')->where('Estado', 'ENVIADO')->whereNull('GmailThreadId')
            ->where('FechaEnvio', '>=', now('UTC')->subDays(7)->format('Y-m-d H:i:s.v'))->orderBy('IdCorreoSaliente')->limit(20)
            ->get(['IdCorreoSaliente', 'MessageId']);
        $n = 0;
        foreach ($rows as $row) {
            $found = $this->locator->find((string) $row->MessageId);
            if ($found !== null && $found['gm_thrid'] !== null) {
                $n += $db->update('UPDATE dbo.movdCorreoSaliente SET GmailThreadId = ?, GmailMsgId = COALESCE(GmailMsgId, ?) WHERE IdCorreoSaliente = ? AND GmailThreadId IS NULL',
                    [$found['gm_thrid'], $found['gm_msgid'], $row->IdCorreoSaliente]);
            }
        }

        return $n;
    }

    private function associateByThread(ConnectionInterface $db): int
    {
        return $db->update(
            "UPDATE e SET IdIncidente = s.IdIncidente, IdCorreoSaliente = s.IdCorreoSaliente, MetodoAsociacion = 'HILO_GMAIL',
                    FechaAsociacion = SYSUTCDATETIME(),
                    IdCircuito = (SELECT CASE WHEN COUNT(*) = 1 THEN MIN(d.IdCircuito) END FROM dbo.movdIncidenteCircuitoDetalle AS d WHERE d.IdIncidente = s.IdIncidente)
               FROM dbo.movdCorreoEntrante AS e
              CROSS APPLY (SELECT TOP 1 o.IdIncidente, o.IdCorreoSaliente FROM dbo.movdCorreoSaliente AS o
                            WHERE o.GmailThreadId = e.GmailThreadId ORDER BY o.IdCorreoSaliente DESC) AS s
              WHERE e.IdIncidente IS NULL AND e.GmailThreadId IS NOT NULL"
        );
    }

    private function saveCursor(ConnectionInterface $db, string $account, string $folder, int $validity, int $uid): void
    {
        $updated = $db->update('UPDATE dbo.movdCorreoBuzon SET UidValidity = ?, UltimoUid = ? WHERE Cuenta = ? AND Carpeta = ?',
            [$validity, $uid, $account, $folder]);
        if ($updated === 0) {
            $db->table('dbo.movdCorreoBuzon')->insert(['Cuenta' => $account, 'Carpeta' => $folder, 'UidValidity' => $validity, 'UltimoUid' => $uid]);
        }
    }

    public static function internalDate(?string $value): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat('j-M-Y H:i:s O', trim($value));

        return $d === false ? null : CarbonImmutable::instance($d)->utc();
    }

    protected function db(): ConnectionInterface
    {
        return DB::connection(BaseDatosIngesta::name());
    }
}
