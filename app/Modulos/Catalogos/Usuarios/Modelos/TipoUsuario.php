<?php

declare(strict_types=1);

namespace App\Modulos\Catalogos\Usuarios\Modelos;

final class TipoUsuario
{
    public function __construct(
        private int $idTipoUsuario,
        private string $descripcion,
        private bool $vigente,
        private ?string $nombreVisible = null
    ) {}

    public function idTipoUsuario(): int
    {
        return $this->idTipoUsuario;
    }

    public function descripcion(): string
    {
        return $this->descripcion;
    }

    /**
     * Nombre que se muestra a las personas. Si falta, se usa la clave técnica (Descripcion).
     */
    public function nombreVisible(): string
    {
        $nombre = trim((string) $this->nombreVisible);

        return $nombre !== '' ? $nombre : $this->descripcion;
    }

    public function vigente(): bool
    {
        return $this->vigente;
    }

    /**
     * @return array{
     *     IdTipoUsuario: int,
     *     Descripcion: string,
     *     NombreVisible: string,
     *     Vigente: bool
     * }
     */
    public function toArray(): array
    {
        return [
            'IdTipoUsuario' => $this->idTipoUsuario,

            // Clave técnica: la usan la autenticación y la autorización; no cambia.
            'Descripcion' => $this->descripcion,

            'NombreVisible' => $this->nombreVisible(),

            'Vigente' => $this->vigente,
        ];
    }
}
