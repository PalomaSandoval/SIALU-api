<?php

namespace App\Modulos\CorreosCircuitos;

use App\Modulos\CorreosCircuitos\Imap\ClienteImap;
use App\Modulos\CorreosCircuitos\Imap\ConectorImap;
use App\Modulos\CorreosCircuitos\Imap\ExcepcionImap;

/**
 * Comprueba en el buzón si un aviso ya salió, buscando su Message-ID en la carpeta "Todos" (\All) o, si no existe,
 * "Enviados" (\Sent). Gmail guarda ahí una copia de todo lo enviado por SMTP con la cuenta, así que antes de
 * reintentar un envío dudoso se puede saber si el primero llegó al servidor y no duplicar el aviso.
 */
class LocalizadorEnviados
{
    private ?ClienteImap $client = null;

    private ?string $folder = null;

    public function __construct(private ConectorImap $connector) {}

    /** Usa una sesión ya abierta (la del procesamiento del buzón). */
    public function useClient(ClienteImap $client): void
    {
        $this->client = $client;
        $this->folder = null;
    }

    /**
     * @return array{gm_msgid:?string,gm_thrid:?string}|null null si no está en el buzón
     *
     * @throws ExcepcionImap si no se pudo consultar (en ese caso no se debe reintentar a ciegas)
     */
    public function find(string $messageId): ?array
    {
        $client = $this->client ??= $this->connector->connect();
        if ($this->folder === null) {
            $this->folder = $client->specialUse('\\All') ?? $client->specialUse('\\Sent')
                ?? throw new ExcepcionImap('El buzón no expone carpetas \\All ni \\Sent (SPECIAL-USE).');
        }
        if ($client->selected() !== $this->folder) {
            $client->examine($this->folder);
        }
        $uids = $client->searchMessageId($messageId);
        if ($uids === []) {
            return null;
        }
        $meta = $client->fetchMeta(max($uids));

        return ['gm_msgid' => $meta['gm_msgid'] ?? null, 'gm_thrid' => $meta['gm_thrid'] ?? null];
    }

    public function close(): void
    {
        $this->client?->logout();
        $this->client = null;
        $this->folder = null;
    }
}
