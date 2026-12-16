<?php

namespace App\Modulos\CorreosCircuitos\Imap;

use App\Modulos\CorreosCircuitos\ConfiguracionCorreos;

/** Abre y autentica una sesión IMAP con la cuenta configurada. Las pruebas registran 'circuit-mail.imap-stream'. */
class ConectorImap
{
    public const STREAM_BINDING = 'circuit-mail.imap-stream';

    public function __construct(private ConfiguracionCorreos $config) {}

    public function connect(): ClienteImap
    {
        $c = $this->config->imap();
        $stream = app()->bound(self::STREAM_BINDING)
            ? app(self::STREAM_BINDING)
            : CanalImapSocket::open($c['host'], $c['port'], $c['encryption'], $c['timeout'], $c['verify_peer']);
        $client = new ClienteImap($stream);
        try {
            $client->greet();
            if ($c['encryption'] === 'starttls') {
                $client->capability();
                $client->startTls();
            }
            $client->capability();
            $client->authenticate($c['username'], $c['password']);
        } catch (\Throwable $e) {
            $stream->close();
            throw $e;
        }

        return $client;
    }
}
