-- Retira las capturas mensuales de la version 1. Esta migracion elimina
-- datos historicos; los reportes vigentes usan movdDispCalculo*.
SET XACT_ABORT ON;

BEGIN TRY
    BEGIN TRANSACTION;

    IF OBJECT_ID(N'dbo.movdDispCaptura', N'U') IS NULL
       OR OBJECT_ID(N'dbo.movdDispCapturaNodo', N'U') IS NULL
       OR OBJECT_ID(N'dbo.movdDispCapturaDia', N'U') IS NULL
       OR OBJECT_ID(N'dbo.movdDispCapturaCaida', N'U') IS NULL
       OR OBJECT_ID(N'dbo.movdDispCapturaResumen', N'U') IS NULL
       OR OBJECT_ID(N'dbo.movdDispSeleccionMes', N'U') IS NULL
        THROW 53401, 'Falta una tabla de capturas mensuales v1.', 1;

    IF EXISTS (
        SELECT 1 FROM dbo.movdDispCaptura
        WHERE MesAnterior <> '2026-10' OR MesActual <> '2026-11'
           OR MesAnterior IS NULL OR MesActual IS NULL
    )
        THROW 53402, 'Existen capturas v1 de otros meses; revisar antes de retirarlas.', 1;

    IF NOT EXISTS (
        SELECT 1 FROM dbo.movdDispCalculo WHERE Mes = '2026-10' AND Estado = 'COMPLETA'
    ) OR NOT EXISTS (
        SELECT 1 FROM dbo.movdDispCalculo WHERE Mes = '2026-11' AND Estado = 'COMPLETA'
    )
        THROW 53403, 'Faltan calculos completos en la version vigente.', 1;

    IF EXISTS (
        SELECT 1 FROM sys.foreign_keys AS fk
        WHERE fk.referenced_object_id IN (
            OBJECT_ID(N'dbo.movdDispCaptura'), OBJECT_ID(N'dbo.movdDispCapturaNodo'),
            OBJECT_ID(N'dbo.movdDispCapturaDia'), OBJECT_ID(N'dbo.movdDispCapturaCaida'),
            OBJECT_ID(N'dbo.movdDispCapturaResumen'), OBJECT_ID(N'dbo.movdDispSeleccionMes')
        ) AND fk.parent_object_id NOT IN (
            OBJECT_ID(N'dbo.movdDispCaptura'), OBJECT_ID(N'dbo.movdDispCapturaNodo'),
            OBJECT_ID(N'dbo.movdDispCapturaDia'), OBJECT_ID(N'dbo.movdDispCapturaCaida'),
            OBJECT_ID(N'dbo.movdDispCapturaResumen'), OBJECT_ID(N'dbo.movdDispSeleccionMes')
        )
    )
        THROW 53404, 'Otra tabla depende de las capturas v1.', 1;

    DROP TABLE dbo.movdDispCapturaCaida;
    DROP TABLE dbo.movdDispSeleccionMes;
    DROP TABLE dbo.movdDispCapturaResumen;
    DROP TABLE dbo.movdDispCapturaDia;
    DROP TABLE dbo.movdDispCapturaNodo;
    DROP TABLE dbo.movdDispCaptura;

    COMMIT TRANSACTION;
END TRY
BEGIN CATCH
    IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;
    THROW;
END CATCH;
