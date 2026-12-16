<?php

namespace App\Modulos\CorreosCircuitos\Imap;

use App\Modulos\CorreosCircuitos\OcultadorCredenciales;

/**
 * Cliente IMAP4rev1 mínimo (RFC 3501) para leer sin modificar: EXAMINE (solo lectura) y BODY.PEEK, así que no
 * cambia marcas \Seen ni mueve mensajes. Usa las extensiones de Gmail (X-GM-MSGID, X-GM-THRID, X-GM-RAW) cuando
 * el servidor anuncia X-GM-EXT-1, y SPECIAL-USE (RFC 6154) para hallar "Todos" / "Enviados" sin depender del idioma.
 */
final class ClienteImap
{
    private int $tag = 0;

    /** @var list<string> */
    private array $capabilities = [];

    private ?string $selected = null;

    public function __construct(private CanalImap $stream) {}

    public function greet(): void
    {
        $line = $this->stream->readLine();
        if (! preg_match('/^\* (OK|PREAUTH)\b/i', $line)) {
            throw new ExcepcionImap('Saludo IMAP inesperado.');
        }
        if (preg_match('/\[CAPABILITY ([^\]]+)\]/i', $line, $m)) {
            $this->capabilities = $this->parseCapabilities($m[1]);
        }
    }

    /** @return list<string> */
    public function capability(): array
    {
        $r = $this->command('CAPABILITY');
        foreach ($r['untagged'] as $item) {
            if (preg_match('/^\* CAPABILITY (.+)$/i', $item['line'], $m)) {
                $this->capabilities = $this->parseCapabilities($m[1]);
            }
        }

        return $this->capabilities;
    }

    public function has(string $capability): bool
    {
        return in_array(strtoupper($capability), $this->capabilities, true);
    }

    public function startTls(): void
    {
        $this->command('STARTTLS');
        $this->stream->enableTls();
        $this->capabilities = [];
    }

    public function authenticate(string $username, string $password): void
    {
        if ($this->has('LOGINDISABLED') && ! $this->has('AUTH=PLAIN')) {
            throw new ExcepcionImap('El servidor IMAP no admite inicio de sesión sin TLS.');
        }
        if ($this->has('AUTH=PLAIN')) {
            $token = base64_encode("\0".$username."\0".$password);
            if ($this->has('SASL-IR')) {
                $this->command('AUTHENTICATE PLAIN '.$token, 'AUTHENTICATE');
            } else {
                $this->command('AUTHENTICATE PLAIN', 'AUTHENTICATE', $token);
            }
        } else {
            $this->command('LOGIN '.$this->quote($username).' '.$this->quote($password), 'LOGIN');
        }
        // Algunos servidores anuncian capacidades distintas tras autenticar.
        $this->capability();
    }

    /** @return array{uidvalidity:int,uidnext:?int,exists:int} */
    public function examine(string $folder): array
    {
        $r = $this->command('EXAMINE '.$this->mailbox($folder), 'EXAMINE');
        $box = ['uidvalidity' => 0, 'uidnext' => null, 'exists' => 0];
        foreach ($r['untagged'] as $item) {
            if (preg_match('/\[UIDVALIDITY (\d+)\]/i', $item['line'], $m)) {
                $box['uidvalidity'] = (int) $m[1];
            } elseif (preg_match('/\[UIDNEXT (\d+)\]/i', $item['line'], $m)) {
                $box['uidnext'] = (int) $m[1];
            } elseif (preg_match('/^\* (\d+) EXISTS$/i', $item['line'], $m)) {
                $box['exists'] = (int) $m[1];
            }
        }
        if ($box['uidvalidity'] < 1) {
            throw new ExcepcionImap('La carpeta no informó UIDVALIDITY.');
        }
        $this->selected = $folder;

        return $box;
    }

    public function selected(): ?string
    {
        return $this->selected;
    }

    /** @return list<array{name:string,flags:list<string>}> */
    public function listMailboxes(): array
    {
        $r = $this->command('LIST "" "*"', 'LIST');
        $boxes = [];
        foreach ($r['untagged'] as $item) {
            if (! preg_match('/^\* LIST \(([^)]*)\) (?:"(?:[^"\\\\]|\\\\.)*"|NIL) (.+)$/i', $item['line'], $m)) {
                continue;
            }
            $name = trim($m[2]);
            if (preg_match('/^\x00LIT(\d+)\x00$/', $name, $lit)) {
                $name = $item['literals'][(int) $lit[1]] ?? '';
            } elseif (str_starts_with($name, '"')) {
                $name = stripcslashes(substr($name, 1, -1));
            }
            $boxes[] = ['name' => $name, 'flags' => preg_split('/\s+/', trim($m[1]), -1, PREG_SPLIT_NO_EMPTY)];
        }

        return $boxes;
    }

    /** Carpeta con la marca SPECIAL-USE indicada (\All, \Sent…), o null. */
    public function specialUse(string $flag): ?string
    {
        foreach ($this->listMailboxes() as $box) {
            foreach ($box['flags'] as $f) {
                if (strcasecmp($f, $flag) === 0) {
                    return $box['name'];
                }
            }
        }

        return null;
    }

    /** @return list<int> */
    public function uidSearch(string $criteria): array
    {
        $r = $this->command('UID SEARCH '.$criteria, 'SEARCH');
        $uids = [];
        foreach ($r['untagged'] as $item) {
            if (preg_match('/^\* SEARCH\b(.*)$/i', $item['line'], $m)) {
                foreach (preg_split('/\s+/', trim($m[1]), -1, PREG_SPLIT_NO_EMPTY) as $n) {
                    if (ctype_digit($n)) {
                        $uids[] = (int) $n;
                    }
                }
            }
        }
        sort($uids);

        return array_values(array_unique($uids));
    }

    /** Busca por Message-ID (sin < >) en la carpeta seleccionada. */
    public function searchMessageId(string $messageId): array
    {
        if (! preg_match('/^[\x21-\x7E]+$/', $messageId) || strpbrk($messageId, "\"\\<>") !== false) {
            throw new ExcepcionImap('Message-ID no apto para búsqueda.');
        }

        return $this->has('X-GM-EXT-1')
            ? $this->uidSearch('X-GM-RAW "rfc822msgid:'.$messageId.'"')
            : $this->uidSearch('HEADER Message-ID "<'.$messageId.'>"');
    }

    /** @return array{uid:int,size:int,internaldate:?string,gm_msgid:?string,gm_thrid:?string}|null */
    public function fetchMeta(int $uid): ?array
    {
        $items = 'UID RFC822.SIZE INTERNALDATE'.($this->has('X-GM-EXT-1') ? ' X-GM-MSGID X-GM-THRID' : '');
        $r = $this->command("UID FETCH {$uid} ({$items})", 'FETCH');
        foreach ($r['untagged'] as $item) {
            $line = $item['line'];
            if (! preg_match('/^\* \d+ FETCH \(/i', $line) || ! preg_match('/\bUID (\d+)/i', $line, $u) || (int) $u[1] !== $uid) {
                continue;
            }

            return [
                'uid' => $uid,
                'size' => preg_match('/\bRFC822\.SIZE (\d+)/i', $line, $m) ? (int) $m[1] : 0,
                'internaldate' => preg_match('/\bINTERNALDATE "([^"]+)"/i', $line, $m) ? $m[1] : null,
                'gm_msgid' => preg_match('/\bX-GM-MSGID (\d+)/i', $line, $m) ? $m[1] : null,
                'gm_thrid' => preg_match('/\bX-GM-THRID (\d+)/i', $line, $m) ? $m[1] : null,
            ];
        }

        return null;
    }

    /** Contenido de BODY.PEEK[$section] ('' = mensaje completo, 'HEADER' = encabezados), o null si no existe. */
    public function fetchBody(int $uid, string $section = ''): ?string
    {
        if (! preg_match('/^[A-Z0-9.]*$/i', $section)) {
            throw new ExcepcionImap('Sección IMAP inválida.');
        }
        $r = $this->command("UID FETCH {$uid} (UID BODY.PEEK[{$section}])", 'FETCH');
        foreach ($r['untagged'] as $item) {
            $line = $item['line'];
            if (! preg_match('/^\* \d+ FETCH \(/i', $line) || ! preg_match('/\bUID (\d+)/i', $line, $u) || (int) $u[1] !== $uid) {
                continue;
            }
            if (preg_match('/BODY\[[^\]]*\](?:<\d+>)? \x00LIT(\d+)\x00/i', $line, $m)) {
                return $item['literals'][(int) $m[1]];
            }
            if (preg_match('/BODY\[[^\]]*\](?:<\d+>)? "((?:[^"\\\\]|\\\\.)*)"/i', $line, $m)) {
                return stripcslashes($m[1]);
            }
        }

        return null;
    }

    public function logout(): void
    {
        try {
            $this->command('LOGOUT');
        } catch (\Throwable) {
            // La sesión ya terminó; no importa.
        } finally {
            $this->stream->close();
        }
    }

    /**
     * Envía un comando y devuelve las respuestas no etiquetadas. Los literales {n} se leen completos y se dejan en
     * 'literals'; en 'line' su lugar queda marcado como \0LITn\0.
     *
     * @return array{status:string,text:string,untagged:list<array{line:string,literals:list<string>}>}
     */
    private function command(string $command, ?string $label = null, ?string $continuation = null): array
    {
        $tag = 'S'.str_pad((string) ++$this->tag, 4, '0', STR_PAD_LEFT);
        $label ??= strtok($command, ' ');
        $this->stream->write("{$tag} {$command}\r\n");
        $untagged = [];
        while (true) {
            $line = $this->stream->readLine();
            if (str_starts_with($line, '+')) {
                if ($continuation === null) {
                    $this->stream->write("*\r\n"); // cancela un AUTHENTICATE inesperado

                    continue;
                }
                $this->stream->write($continuation."\r\n");
                $continuation = null;

                continue;
            }
            if (str_starts_with($line, $tag.' ')) {
                $rest = substr($line, strlen($tag) + 1);
                $status = strtoupper((string) strtok($rest, ' '));
                $text = trim(substr($rest, strlen($status)));
                if ($status !== 'OK') {
                    throw new ExcepcionImap("IMAP {$label}: {$status} ".OcultadorCredenciales::clean($text, 300));
                }

                return ['status' => $status, 'text' => $text, 'untagged' => $untagged];
            }
            $literals = [];
            while (preg_match('/\{(\d+)\+?\}$/', $line, $m)) {
                $literals[] = $this->stream->read((int) $m[1]);
                $line = substr($line, 0, -strlen($m[0]))."\x00LIT".(count($literals) - 1)."\x00".$this->stream->readLine();
            }
            if (str_starts_with($line, '* BYE') && $label !== 'LOGOUT') {
                throw new ExcepcionImap('El servidor IMAP cerró la sesión: '.OcultadorCredenciales::clean(substr($line, 5), 300));
            }
            $untagged[] = ['line' => $line, 'literals' => $literals];
        }
    }

    /** @return list<string> */
    private function parseCapabilities(string $text): array
    {
        return array_values(array_map('strtoupper', preg_split('/\s+/', trim($text), -1, PREG_SPLIT_NO_EMPTY)));
    }

    private function quote(string $value): string
    {
        if (preg_match('/[\r\n\x00]/', $value) || ! mb_check_encoding($value, 'ASCII')) {
            throw new ExcepcionImap('Valor no apto para LOGIN; el servidor debe admitir AUTH=PLAIN.');
        }

        return '"'.addcslashes($value, '"\\').'"';
    }

    private function mailbox(string $name): string
    {
        if (preg_match('/[\r\n\x00]/', $name) || ! mb_check_encoding($name, 'ASCII')) {
            throw new ExcepcionImap('Nombre de carpeta inválido (use el nombre IMAP codificado, como lo devuelve LIST).');
        }

        return '"'.addcslashes($name, '"\\').'"';
    }
}
