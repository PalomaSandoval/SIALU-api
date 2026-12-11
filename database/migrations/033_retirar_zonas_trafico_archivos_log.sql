-- Retira dos estructuras vacias sin uso operativo: zonas de trafico y
-- metadatos de archivos de log. Conserva los eventos y el staging existentes.
SET XACT_ABORT ON;

BEGIN TRY
    BEGIN TRANSACTION;

    IF OBJECT_ID(N'dbo.catdZonaTrafico', N'U') IS NULL
       OR OBJECT_ID(N'dbo.movdArchivosLog', N'U') IS NULL
       OR OBJECT_ID(N'dbo.vwEventosDetalle', N'V') IS NULL
        THROW 53301, 'Falta una tabla o la vista de eventos esperada.', 1;

    IF EXISTS (SELECT 1 FROM dbo.catdZonaTrafico WITH (TABLOCKX, HOLDLOCK))
       OR EXISTS (SELECT 1 FROM dbo.movdArchivosLog WITH (TABLOCKX, HOLDLOCK))
        THROW 53302, 'Alguna tabla por retirar contiene datos.', 1;

    IF EXISTS (
        SELECT 1 FROM dbo.movdEventos WITH (TABLOCKX, HOLDLOCK)
        WHERE IdArchivoLog IS NOT NULL OR NumeroLineaArchivo IS NOT NULL
    )
       OR EXISTS (
        SELECT 1 FROM dbo.movdstgEventos WITH (TABLOCKX, HOLDLOCK)
        WHERE IdArchivoLog IS NOT NULL
    )
        THROW 53303, 'Eventos o staging contienen referencias a archivos de log.', 1;

    EXEC(N'CREATE OR ALTER VIEW dbo.vwEventosDetalle AS
        SELECT e.FechaEvento, e.IdEvento, f.Nombre AS Fuente,
               t.Dominio, t.Nombre AS TipoEvento,
               s.Nombre AS Severidad, s.Nivel AS NivelSeveridad,
               ac.Nombre AS Accion, ac.Resultado AS ResultadoAccion,
               ao.Nombre AS ActivoOrigen, ad.Nombre AS ActivoDestino,
               e.IPOrigen, e.IPDestino, e.Descripcion
        FROM dbo.movdEventos AS e
        JOIN dbo.catcFuentes AS f ON f.IdFuente = e.IdFuente
        JOIN dbo.catdTipoEventos AS t ON t.IdTipoEvento = e.IdTipoEvento
        JOIN dbo.catcSeveridad AS s ON s.IdSeveridad = e.IdSeveridad
        LEFT JOIN dbo.catcAcciones AS ac ON ac.IdAccion = e.IdAccion
        LEFT JOIN dbo.catdActivos AS ao ON ao.IdActivo = e.IdActivoOrigen
        LEFT JOIN dbo.catdActivos AS ad ON ad.IdActivo = e.IdActivoDestino');

    ALTER TABLE dbo.movdEventos DROP CONSTRAINT FK_movdEventos_ArchivoLog;
    ALTER TABLE dbo.movdstgEventos DROP CONSTRAINT FK_movdstgEventos_Archivo;
    ALTER TABLE dbo.movdEventos DROP COLUMN IdArchivoLog, NumeroLineaArchivo;
    ALTER TABLE dbo.movdstgEventos DROP COLUMN IdArchivoLog;

    DROP TABLE dbo.movdArchivosLog;
    DROP TABLE dbo.catdZonaTrafico;

    COMMIT TRANSACTION;
END TRY
BEGIN CATCH
    IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;
    THROW;
END CATCH;
