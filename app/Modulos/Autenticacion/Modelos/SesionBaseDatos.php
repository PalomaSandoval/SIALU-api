<?php

declare(strict_types=1);

namespace App\Modulos\Autenticacion\Modelos;

use InvalidArgumentException;

/**
 * Representa un registro de movcSesiones.
 */
final class SesionBaseDatos
{
    private int $idSesion;

    private int $idUsuario;

    private string $ip;

    private string $host;

    private string $fechaInicio;

    private ?string $fechaFin;

    private int $tiempoSesion;

    private string $estatusSesion;

    public function __construct(
        int $idSesion,
        int $idUsuario,
        string $ip,
        string $host,
        string $fechaInicio,
        ?string $fechaFin,
        int $tiempoSesion,
        string $estatusSesion
    ) {
        if ($idSesion < 1) {
            throw new InvalidArgumentException(
                'IdSesion debe ser mayor que cero.'
            );
        }

        if ($idUsuario < 1) {
            throw new InvalidArgumentException(
                'IdUsuario debe ser mayor que cero.'
            );
        }

        $estatusSesion = EstadoSesion::normalize(
            $estatusSesion
        );

        $this->idSesion = $idSesion;
        $this->idUsuario = $idUsuario;
        $this->ip = trim($ip);
        $this->host = trim($host);

        $this->fechaInicio = trim($fechaInicio);

        $this->fechaFin =
            $fechaFin !== null && trim($fechaFin) !== ''
                ? trim($fechaFin)
                : null;

        $this->tiempoSesion = max(
            0,
            $tiempoSesion
        );

        $this->estatusSesion = $estatusSesion;
    }

    public function idSesion(): int
    {
        return $this->idSesion;
    }

    public function idUsuario(): int
    {
        return $this->idUsuario;
    }

    public function ip(): string
    {
        return $this->ip;
    }

    public function host(): string
    {
        return $this->host;
    }

    public function fechaInicio(): string
    {
        return $this->fechaInicio;
    }

    public function fechaFin(): ?string
    {
        return $this->fechaFin;
    }

    public function tiempoSesion(): int
    {
        return $this->tiempoSesion;
    }

    public function estatusSesion(): string
    {
        return $this->estatusSesion;
    }

    public function activa(): bool
    {
        return $this->estatusSesion
            === EstadoSesion::ACTIVE;
    }

    public function cerrada(): bool
    {
        return $this->estatusSesion
            === EstadoSesion::CLOSED;
    }

    public function expirada(): bool
    {
        return $this->estatusSesion
            === EstadoSesion::EXPIRED;
    }
}
