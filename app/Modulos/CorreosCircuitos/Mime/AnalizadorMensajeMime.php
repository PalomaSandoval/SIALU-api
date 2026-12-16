<?php

namespace App\Modulos\CorreosCircuitos\Mime;

use Carbon\CarbonImmutable;

/**
 * Lector de mensajes RFC 5322 / MIME suficiente para auditoría: encabezados decodificados (RFC 2047), direcciones,
 * identificadores de mensaje, primer text/plain y text/html (base64 / quoted-printable, convertidos a UTF-8) y
 * metadatos de adjuntos. No ejecuta ni interpreta el contenido.
 */
final class AnalizadorMensajeMime
{
    private const MAX_DEPTH = 20;

    /**
     * @return array{headers_raw:string,message_id:?string,in_reply_to:list<string>,references:list<string>,
     *   from:?array{name:?string,address:string},to:list<array{name:?string,address:string}>,cc:list<array{name:?string,address:string}>,
     *   reply_to:list<array{name:?string,address:string}>,subject:?string,date:?CarbonImmutable,text:?string,html:?string,
     *   attachments:list<array{filename:?string,type:string,size:int}>,automatic:bool}
     */
    public function parse(string $raw): array
    {
        [$headerBlock, $body] = self::split($raw);
        $headers = self::parseHeaders($headerBlock);
        $result = ['text' => null, 'html' => null, 'attachments' => []];
        $this->walk($headers, $body, $result, 0);
        $text = $result['text'];
        if ($text === null && $result['html'] !== null) {
            $text = self::htmlToText($result['html']);
        }
        $from = self::addresses(self::first($headers, 'from'));
        $contentType = self::contentType(self::first($headers, 'content-type'));
        $auto = self::first($headers, 'auto-submitted');
        $precedence = strtolower(trim((string) self::first($headers, 'precedence')));
        $fromAddress = $from[0]['address'] ?? '';

        return [
            'headers_raw' => self::utf8($headerBlock),
            'message_id' => self::ids(self::first($headers, 'message-id'))[0] ?? null,
            'in_reply_to' => self::ids(self::first($headers, 'in-reply-to')),
            'references' => self::ids(self::first($headers, 'references')),
            'from' => $from[0] ?? null,
            'to' => self::addresses(self::all($headers, 'to')),
            'cc' => self::addresses(self::all($headers, 'cc')),
            'reply_to' => self::addresses(self::first($headers, 'reply-to')),
            'subject' => ($s = self::first($headers, 'subject')) === null ? null : self::decodeHeader($s),
            'date' => self::date(self::first($headers, 'date')),
            'text' => $text,
            'html' => $result['html'],
            'attachments' => $result['attachments'],
            'automatic' => ($auto !== null && strtolower(trim($auto)) !== 'no')
                || self::first($headers, 'x-autoreply') !== null || self::first($headers, 'x-autorespond') !== null
                || in_array($precedence, ['bulk', 'junk', 'list', 'auto_reply'], true)
                || $contentType['type'] === 'multipart/report'
                || (bool) preg_match('/^(mailer-daemon|postmaster)@/i', $fromAddress),
        ];
    }

    /** Solo encabezados (para mensajes que exceden el límite y se leyeron con BODY.PEEK[HEADER]). */
    public function parseHeadersOnly(string $headerBlock): array
    {
        return $this->parse(rtrim($headerBlock, "\r\n")."\r\n\r\n");
    }

    private function walk(array $headers, string $body, array &$result, int $depth): void
    {
        if ($depth > self::MAX_DEPTH) {
            return;
        }
        $ct = self::contentType(self::first($headers, 'content-type'));
        $disposition = self::contentType(self::first($headers, 'content-disposition'));
        $filename = $disposition['params']['filename'] ?? $ct['params']['name'] ?? null;
        if (str_starts_with($ct['type'], 'multipart/') && ! empty($ct['params']['boundary'])) {
            foreach (self::splitMultipart($body, $ct['params']['boundary']) as $part) {
                [$h, $b] = self::split($part);
                $this->walk(self::parseHeaders($h), $b, $result, $depth + 1);
            }

            return;
        }
        $decoded = self::decodeTransfer($body, strtolower(trim((string) self::first($headers, 'content-transfer-encoding'))));
        $attachment = $disposition['type'] === 'attachment' || ($filename !== null && $filename !== '');
        if (! $attachment && $ct['type'] === 'text/plain' && $result['text'] === null) {
            $result['text'] = self::utf8($decoded, $ct['params']['charset'] ?? null);
        } elseif (! $attachment && $ct['type'] === 'text/html' && $result['html'] === null) {
            $result['html'] = self::utf8($decoded, $ct['params']['charset'] ?? null);
        } elseif ($attachment || ! str_starts_with($ct['type'], 'text/')) {
            $result['attachments'][] = [
                'filename' => $filename === null ? null : self::decodeHeader($filename),
                'type' => $ct['type'],
                'size' => strlen($decoded),
            ];
        }
    }

    /** @return array{0:string,1:string} */
    public static function split(string $raw): array
    {
        if (preg_match('/\A\r?\n/', $raw)) {
            return ['', preg_replace('/\A\r?\n/', '', $raw)];
        }
        $crlf = strpos($raw, "\r\n\r\n");
        $lf = strpos($raw, "\n\n");
        if ($crlf === false && $lf === false) {
            return [$raw, ''];
        }
        if ($crlf !== false && ($lf === false || $crlf <= $lf)) {
            return [substr($raw, 0, $crlf), substr($raw, $crlf + 4)];
        }

        return [substr($raw, 0, $lf), substr($raw, $lf + 2)];
    }

    /** @return array<string,list<string>> nombre en minúsculas => valores sin desplegar */
    public static function parseHeaders(string $block): array
    {
        $headers = [];
        $name = null;
        foreach (preg_split('/\r\n|\n/', $block) as $line) {
            if ($line === '') {
                continue;
            }
            if (($line[0] === ' ' || $line[0] === "\t") && $name !== null) {
                $last = count($headers[$name]) - 1;
                $headers[$name][$last] .= ' '.ltrim($line);

                continue;
            }
            $pos = strpos($line, ':');
            if ($pos === false) {
                $name = null;

                continue;
            }
            $name = strtolower(trim(substr($line, 0, $pos)));
            $headers[$name][] = trim(substr($line, $pos + 1));
        }

        return $headers;
    }

    private static function first(array $headers, string $name): ?string
    {
        return $headers[$name][0] ?? null;
    }

    private static function all(array $headers, string $name): ?string
    {
        return isset($headers[$name]) ? implode(', ', $headers[$name]) : null;
    }

    public static function decodeHeader(string $value): string
    {
        if (str_contains($value, '=?')) {
            // Palabras codificadas adyacentes se unen sin el espacio intermedio (RFC 2047 §6.2).
            $value = preg_replace('/(\?=)\s+(=\?)/', '$1$2', $value);
            $decoded = @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
            if ($decoded !== false) {
                return self::utf8($decoded);
            }
        }

        return self::utf8($value);
    }

    /** @return array{type:string,params:array<string,string>} */
    public static function contentType(?string $value): array
    {
        if ($value === null || trim($value) === '') {
            return ['type' => 'text/plain', 'params' => []];
        }
        $parts = self::splitOutsideQuotes($value, ';');
        $type = strtolower(trim(array_shift($parts)));
        $params = [];
        $continued = [];
        foreach ($parts as $p) {
            $eq = strpos($p, '=');
            if ($eq === false) {
                continue;
            }
            $key = strtolower(trim(substr($p, 0, $eq)));
            $val = trim(substr($p, $eq + 1));
            if (strlen($val) >= 2 && $val[0] === '"' && str_ends_with($val, '"')) {
                $val = stripcslashes(substr($val, 1, -1));
            }
            if (preg_match('/^(.+?)\*(\d+)?(\*)?$/', $key, $m)) { // RFC 2231
                $extended = ($m[3] ?? '') === '*' || ($m[2] ?? '') === '';
                $continued[$m[1]][(int) ($m[2] ?? 0)] = [$val, $extended];

                continue;
            }
            $params[$key] = $val;
        }
        foreach ($continued as $key => $pieces) {
            ksort($pieces);
            $charset = null;
            $text = '';
            foreach ($pieces as $i => [$val, $extended]) {
                if ($extended) {
                    if ($i === 0 && preg_match("/^([^']*)'[^']*'(.*)$/s", $val, $m)) {
                        $charset = $m[1] ?: null;
                        $val = $m[2];
                    }
                    $val = rawurldecode($val);
                }
                $text .= $val;
            }
            $params[$key] = self::utf8($text, $charset);
        }

        return ['type' => $type === '' ? 'text/plain' : $type, 'params' => $params];
    }

    /** @return list<string> */
    public static function splitMultipart(string $body, string $boundary): array
    {
        $delimiter = '--'.$boundary;
        $parts = [];
        $current = null;
        foreach (preg_split('/\r\n|\n/', $body) as $line) {
            $trimmed = rtrim($line, " \t");
            if ($trimmed === $delimiter.'--') {
                if ($current !== null) {
                    $parts[] = $current;
                }
                $current = null;

                break;
            }
            if ($trimmed === $delimiter) {
                if ($current !== null) {
                    $parts[] = $current;
                }
                $current = [];

                continue;
            }
            if ($current !== null) {
                $current[] = $line;
            }
        }
        if ($current !== null) {
            $parts[] = $current;
        }

        return array_map(fn (array $lines) => implode("\r\n", $lines), $parts);
    }

    public static function decodeTransfer(string $body, string $encoding): string
    {
        return match ($encoding) {
            'base64' => (string) base64_decode((string) preg_replace('/[^A-Za-z0-9+\/=]/', '', $body)),
            'quoted-printable' => quoted_printable_decode($body),
            default => $body,
        };
    }

    public static function utf8(string $value, ?string $charset = null): string
    {
        $charset = strtolower(trim((string) $charset));
        $out = null;
        if ($charset !== '' && ! in_array($charset, ['utf-8', 'utf8', 'us-ascii', 'ascii'], true)) {
            try {
                $out = mb_convert_encoding($value, 'UTF-8', $charset);
            } catch (\ValueError) {
                $out = @iconv($charset, 'UTF-8//IGNORE', $value) ?: null;
            }
        } elseif (mb_check_encoding($value, 'UTF-8')) {
            $out = $value;
        }
        $out ??= mb_convert_encoding($value, 'UTF-8', 'Windows-1252');

        return str_replace("\0", '', $out);
    }

    /** @return list<string> identificadores sin < > */
    public static function ids(?string $value): array
    {
        if ($value === null) {
            return [];
        }
        preg_match_all('/<([^<>\s]+)>/', $value, $m);
        $ids = $m[1];
        if ($ids === [] && preg_match('/^[^\s<>]+@[^\s<>]+$/', trim($value))) {
            $ids = [trim($value)];
        }

        return array_values(array_unique($ids));
    }

    /** @return list<array{name:?string,address:string}> */
    public static function addresses(?string $value): array
    {
        if ($value === null || trim($value) === '') {
            return [];
        }
        $list = [];
        foreach (self::splitOutsideQuotes($value, ',') as $item) {
            $item = trim(preg_replace('/^[^"<]*:\s*/', '', trim($item)) ?? ''); // grupo "nombre: a, b;"
            $item = rtrim($item, '; ');
            if ($item === '') {
                continue;
            }
            $name = null;
            if (preg_match('/^(.*)<([^<>]+)>\s*(?:\(.*\))?$/s', $item, $m)) {
                $address = trim($m[2]);
                $name = trim($m[1]);
            } else {
                $address = trim(preg_replace('/\(.*?\)/', '', $item) ?? '');
                if (preg_match('/\((.*?)\)/', $item, $c)) {
                    $name = $c[1];
                }
            }
            if (! str_contains($address, '@')) {
                continue;
            }
            if ($name !== null) {
                $name = trim($name);
                if (strlen($name) >= 2 && $name[0] === '"' && str_ends_with($name, '"')) {
                    $name = stripcslashes(substr($name, 1, -1));
                }
                $name = $name === '' ? null : self::decodeHeader($name);
            }
            $list[] = ['name' => $name, 'address' => strtolower(self::utf8($address))];
        }

        return $list;
    }

    public static function date(?string $value): ?CarbonImmutable
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        $clean = trim(preg_replace('/\([^)]*\)/', '', $value) ?? '');
        $ts = strtotime($clean);

        return $ts === false ? null : CarbonImmutable::createFromTimestampUTC($ts);
    }

    public static function htmlToText(string $html): string
    {
        $html = preg_replace('#<(script|style|head)\b[^>]*>.*?</\1>#is', '', $html) ?? $html;
        $html = preg_replace('#<br\s*/?>|</(p|div|tr|li|h[1-6]|blockquote)>#i', "\n", $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t]+\n/", "\n", $text) ?? $text;

        return trim(preg_replace("/\n{3,}/", "\n\n", $text) ?? $text);
    }

    /** @return list<string> */
    private static function splitOutsideQuotes(string $value, string $separator): array
    {
        $parts = [];
        $buffer = '';
        $quoted = false;
        $angle = 0;
        $paren = 0;
        $len = strlen($value);
        for ($i = 0; $i < $len; $i++) {
            $ch = $value[$i];
            if ($ch === '\\' && $quoted && $i + 1 < $len) {
                $buffer .= $ch.$value[++$i];

                continue;
            }
            if ($ch === '"') {
                $quoted = ! $quoted;
            } elseif (! $quoted) {
                $angle += $ch === '<' ? 1 : ($ch === '>' ? -1 : 0);
                $paren += $ch === '(' ? 1 : ($ch === ')' ? -1 : 0);
                if ($ch === $separator && $angle <= 0 && $paren <= 0) {
                    $parts[] = $buffer;
                    $buffer = '';

                    continue;
                }
            }
            $buffer .= $ch;
        }
        $parts[] = $buffer;

        return $parts;
    }
}
