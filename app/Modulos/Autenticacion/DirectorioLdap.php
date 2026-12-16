<?php

namespace App\Modulos\Autenticacion;

interface DirectorioLdap
{
    public function authenticate(string $uid, string $password): array;

    public function findUser(string $uid): ?array;
}
