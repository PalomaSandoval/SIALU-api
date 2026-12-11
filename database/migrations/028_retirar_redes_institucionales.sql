-- Retira la clasificacion institucional por red, sustituida por la clasificacion por IP.
-- Solo se ejecuta si el catalogo esta vacio y los eventos no guardan referencias.
-- Las migraciones anteriores se conservan como historial y no deben reejecutarse.
SET XACT_ABORT ON;

BEGIN TRY
    BEGIN TRANSACTION;

    IF OBJECT_ID(N'dbo.catdRedesInstitucionales', N'U') IS NULL
        THROW 52801, 'catdRedesInstitucionales no existe.', 1;

    IF EXISTS (SELECT 1 FROM dbo.catdRedesInstitucionales WITH (TABLOCKX, HOLDLOCK))
        THROW 52802, 'catdRedesInstitucionales contiene datos; no se puede retirar.', 1;

    IF EXISTS (
        SELECT 1 FROM dbo.movdEventos WITH (TABLOCKX, HOLDLOCK)
        WHERE IdRedOrigen IS NOT NULL OR IdRedDestino IS NOT NULL
    )
        THROW 52803, 'movdEventos contiene referencias a redes institucionales.', 1;

    IF OBJECT_ID(N'dbo.fnRedDeIP', N'IF') IS NOT NULL
        DROP FUNCTION dbo.fnRedDeIP;

    IF OBJECT_ID(N'dbo.sp_catdRedesInstitucionales', N'P') IS NOT NULL
        DROP PROCEDURE dbo.sp_catdRedesInstitucionales;

    ALTER TABLE dbo.movdEventos DROP CONSTRAINT FK_movdEventos_RedOrigen;
    ALTER TABLE dbo.movdEventos DROP CONSTRAINT FK_movdEventos_RedDestino;
    ALTER TABLE dbo.movdEventos DROP COLUMN IdRedOrigen, IdRedDestino;

    DROP TABLE dbo.catdRedesInstitucionales;

    COMMIT TRANSACTION;
END TRY
BEGIN CATCH
    IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;
    THROW;
END CATCH;
