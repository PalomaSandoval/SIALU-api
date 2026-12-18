<?php

namespace App\Modulos\CorreosCircuitos;

use App\Modulos\CorreosCircuitos\Imap\ClienteImap;
use App\Modulos\CorreosCircuitos\Imap\ConectorImap;
use App\Modulos\CorreosCircuitos\Imap\ExcepcionImap;

/**
 * Comprueba si un aviso ya salió, buscando su Message-ID en "Enviados" (\Sent) y luego en "Todos" (\All).
 * Gmail guarda ahí una copia de todo lo enviado por SMTP con la cuenta, así que antes de
 * reintentar un envío dudoso se puede saber si el primero llegó al servidor y no duplicar el aviso.
 */
class LocalizadorEnviados
{
    private ?ClienteImap $client = null;

    /** @var list<string>|null */
    private ?array $folders = null;

    public function __construct(private ConectorImap $connector) {}

    /**
     * @return array{gm_msgid:?string,gm_thrid:?string}|null null si no está en el buzón
     *
     * @throws ExcepcionImap si no se pudo consultar (en ese caso no se debe reintentar a ciegas)
     */
    public function find(string $messageId): ?array
    {
        $client = $this->client ??= $this->connector->connect();
        if ($this->folders === null) {
            $this->folders = array_values(array_unique(array_filter([
                $client->specialUse('\\Sent'), $client->specialUse('\\All'),
            ])));
            if ($this->folders === []) {
                throw new ExcepcionImap('El buzón no expone carpetas \\All ni \\Sent (SPECIAL-USE).');
            }
        }
        foreach ($this->folders as $folder) {
            if ($client->selected() !== $folder) {
                $client->examine($folder);
            }
            $uids = $client->searchMessageId($messageId);
            if ($uids !== []) {
                $meta = $client->fetchMeta(max($uids));

                return ['gm_msgid' => $meta['gm_msgid'] ?? null, 'gm_thrid' => $meta['gm_thrid'] ?? null];
            }
        }

        return null;
    }

    public function close(): void
    {
        $this->client?->logout();
        $this->client = null;
        $this->folders = null;
    }
}
