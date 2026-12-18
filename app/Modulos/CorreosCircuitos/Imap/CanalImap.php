<?php

namespace App\Modulos\CorreosCircuitos\Imap;

/** Canal de bytes con el servidor IMAP. Las pruebas usan una implementación con respuestas guionizadas. */
interface CanalImap
{
    /** Una línea sin el CRLF final. */
    public function readLine(): string;

    /** Exactamente $bytes bytes (literal IMAP). */
    public function read(int $bytes): string;

    public function write(#[\SensitiveParameter] string $data): void;

    public function enableTls(): void;

    public function close(): void;
}
