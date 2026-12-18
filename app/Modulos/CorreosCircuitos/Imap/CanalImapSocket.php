<?php

namespace App\Modulos\CorreosCircuitos\Imap;

final class CanalImapSocket implements CanalImap
{
    /** @param resource $socket */
    private function __construct(private $socket, private string $host) {}

    public static function open(string $host, int $port, string $encryption, int $timeout, bool $verifyPeer): self
    {
        $context = stream_context_create(['ssl' => [
            'verify_peer' => $verifyPeer,
            'verify_peer_name' => $verifyPeer,
            'peer_name' => $host,
            'SNI_enabled' => true,
        ]]);
        $scheme = $encryption === 'ssl' ? 'ssl' : 'tcp';
        $socket = @stream_socket_client("{$scheme}://{$host}:{$port}", $errno, $error, $timeout, STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            throw new ExcepcionImap("No se pudo conectar a {$host}:{$port} ({$errno}).");
        }
        stream_set_timeout($socket, $timeout);

        return new self($socket, $host);
    }

    public function readLine(): string
    {
        $line = '';
        while (! str_ends_with($line, "\n")) {
            $chunk = fgets($this->socket, 65536);
            if ($chunk === false) {
                $this->failIfTimedOut();
                throw new ExcepcionImap('El servidor IMAP cerró la conexión.');
            }
            $line .= $chunk;
        }

        return rtrim($line, "\r\n");
    }

    public function read(int $bytes): string
    {
        $data = '';
        while (strlen($data) < $bytes) {
            $chunk = fread($this->socket, min(65536, $bytes - strlen($data)));
            if ($chunk === false || $chunk === '') {
                $this->failIfTimedOut();
                if (feof($this->socket)) {
                    throw new ExcepcionImap('El servidor IMAP cerró la conexión durante un literal.');
                }
                continue;
            }
            $data .= $chunk;
        }

        return $data;
    }

    public function write(#[\SensitiveParameter] string $data): void
    {
        $written = 0;
        while ($written < strlen($data)) {
            $n = fwrite($this->socket, substr($data, $written));
            if ($n === false || $n === 0) {
                throw new ExcepcionImap('No se pudo escribir en la conexión IMAP.');
            }
            $written += $n;
        }
    }

    public function enableTls(): void
    {
        $ok = @stream_socket_enable_crypto($this->socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT') ? STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT : 0));
        if ($ok !== true) {
            throw new ExcepcionImap("No se pudo negociar TLS con {$this->host}.");
        }
    }

    public function close(): void
    {
        if (is_resource($this->socket)) {
            fclose($this->socket);
        }
    }

    private function failIfTimedOut(): void
    {
        if (stream_get_meta_data($this->socket)['timed_out'] ?? false) {
            throw new ExcepcionImap('Tiempo de espera agotado con el servidor IMAP.');
        }
    }
}
