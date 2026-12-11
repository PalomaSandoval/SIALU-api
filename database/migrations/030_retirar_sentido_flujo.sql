-- Retira la clasificacion de sentido de flujo que nunca se activo en SIALU.
-- La vista de eventos conserva todos sus campos ajenos a esta clasificacion.
SET XACT_ABORT ON;

BEGIN TRY
    BEGIN TRANSACTION;

    IF OBJECT_ID(N'dbo.catcSentidoFlujo', N'U') IS NULL
        THROW 53001, 'catcSentidoFlujo no existe.', 1;

    IF OBJECT_ID(N'dbo.vwEventosDetalle', N'V') IS NULL
        THROW 53002, 'vwEventosDetalle no existe.', 1;

    IF EXISTS (SELECT 1 FROM dbo.catcSentidoFlujo WITH (TABLOCKX, HOLDLOCK))
        THROW 53003, 'catcSentidoFlujo contiene datos.', 1;

    IF EXISTS (
        SELECT 1 FROM dbo.movdEventos WITH (TABLOCKX, HOLDLOCK)
        WHERE IdSentidoFlujo IS NOT NULL
           OR EsOrigenInterno IS NOT NULL
           OR EsDestinoInterno IS NOT NULL
    )
        THROW 53004, 'Los eventos contienen clasificaciones de sentido de flujo.', 1;

    EXEC(N'CREATE OR ALTER VIEW dbo.vwEventosDetalle AS
        SELECT e.FechaEvento, e.IdEvento, f.Nombre AS Fuente,
               t.Dominio, t.Nombre AS TipoEvento,
               s.Nombre AS Severidad, s.Nivel AS NivelSeveridad,
               ac.Nombre AS Accion, ac.Resultado AS ResultadoAccion,
               ao.Nombre AS ActivoOrigen, ad.Nombre AS ActivoDestino,
               e.IPOrigen, e.IPDestino,
               e.Descripcion, e.IdArchivoLog, e.NumeroLineaArchivo
        FROM dbo.movdEventos AS e
        JOIN dbo.catcFuentes AS f ON f.IdFuente = e.IdFuente
        JOIN dbo.catdTipoEventos AS t ON t.IdTipoEvento = e.IdTipoEvento
        JOIN dbo.catcSeveridad AS s ON s.IdSeveridad = e.IdSeveridad
        LEFT JOIN dbo.catcAcciones AS ac ON ac.IdAccion = e.IdAccion
        LEFT JOIN dbo.catdActivos AS ao ON ao.IdActivo = e.IdActivoOrigen
        LEFT JOIN dbo.catdActivos AS ad ON ad.IdActivo = e.IdActivoDestino');

    IF OBJECT_ID(N'dbo.sp_catcSentidoFlujo', N'P') IS NOT NULL
        DROP PROCEDURE dbo.sp_catcSentidoFlujo;

    ALTER TABLE dbo.movdEventos DROP CONSTRAINT FK_movdEventos_Sentido;
    ALTER TABLE dbo.movdEventos DROP COLUMN IdSentidoFlujo, EsOrigenInterno, EsDestinoInterno;
    DROP TABLE dbo.catcSentidoFlujo;

    COMMIT TRANSACTION;
END TRY
BEGIN CATCH
    IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;
    THROW;
END CATCH;
