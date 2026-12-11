-- Retira la tabla de auditoria vacia que no usa la aplicacion actual.
SET XACT_ABORT ON;

BEGIN TRY
    BEGIN TRANSACTION;

    IF OBJECT_ID(N'dbo.movcAuditoriaMovimientos', N'U') IS NULL
        THROW 53101, 'movcAuditoriaMovimientos no existe.', 1;

    IF EXISTS (SELECT 1 FROM dbo.movcAuditoriaMovimientos WITH (TABLOCKX, HOLDLOCK))
        THROW 53102, 'movcAuditoriaMovimientos contiene datos.', 1;

    IF EXISTS (
        SELECT 1 FROM sys.foreign_keys
        WHERE referenced_object_id = OBJECT_ID(N'dbo.movcAuditoriaMovimientos')
    )
        THROW 53103, 'Otra tabla depende de movcAuditoriaMovimientos.', 1;

    DROP TABLE dbo.movcAuditoriaMovimientos;

    COMMIT TRANSACTION;
END TRY
BEGIN CATCH
    IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;
    THROW;
END CATCH;
