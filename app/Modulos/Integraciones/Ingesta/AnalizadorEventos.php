<?php

namespace App\Modulos\Integraciones\Ingesta;

interface AnalizadorEventos
{
    /**
     * @param  array<string, mixed>  $rawEvent
     * @return array<string, mixed>
     */
    public function parse(array $rawEvent): array;
}
