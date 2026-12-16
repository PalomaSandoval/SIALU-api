<?php

namespace App\Modulos\Integraciones\Orion\Comandos;

use App\Modulos\Integraciones\Ingesta\BaseDatosIngesta;
use App\Modulos\Integraciones\Orion\FuenteEventosOrion;
use App\Modulos\Integraciones\Orion\MetadatosActivosOrion;
use Illuminate\Console\Command;

final class ImportarMetadatosActivosOrionCommand extends Command
{
    protected $signature = 'sialu:orion-asset-metadata {--persist : Guarda los metadatos faltantes}';
    protected $description = 'Completa hostname, contacto y descripción de activos desde Orion';

    public function handle(FuenteEventosOrion $orion, MetadatosActivosOrion $metadata): int
    {
        try {
            BaseDatosIngesta::verifyConfiguredConnection();
            $report = $metadata->sync($orion->obtenerNodos(), (bool) $this->option('persist'));
            $this->line(json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('No se completó la importación de metadatos: '.class_basename($e));
            return self::FAILURE;
        }
    }
}
