<?php

declare(strict_types=1);

namespace App\Modulos\Autenticacion;

use RuntimeException;

final class RechazoLdap extends RuntimeException
{
    public const CREDENCIALES = 'credenciales';
    public const BLOQUEADA = 'bloqueada';
    public const GRUPO = 'grupo';

    public function __construct(public readonly string $motivo)
    {
        parent::__construct('Autenticación LDAP rechazada.');
    }
}
