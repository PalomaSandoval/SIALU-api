<?php

namespace App\Console\Commands;

use App\Integrations\Orion\OrionEventSource;
use App\Services\Catalogos\OrionAssetMetadata;
use App\Services\Ingestion\IngestionDatabase;
use Illuminate\Console\Command;

final class ImportOrionAssetMetadata extends Command
{
    protected $signature = 'sialu:orion-asset-metadata {--persist : Guarda los metadatos faltantes}';
    protected $description = 'Completa hostname, contacto y descripción de activos desde Orion';

    public function handle(OrionEventSource $orion, OrionAssetMetadata $metadata): int
    {
        try {
            IngestionDatabase::verifyConfiguredConnection();
            $report = $metadata->sync($orion->obtenerNodos(), (bool) $this->option('persist'));
            $this->line(json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('No se completó la importación de metadatos: '.class_basename($e));
            return self::FAILURE;
        }
    }
}
