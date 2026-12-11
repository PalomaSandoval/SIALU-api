-- Retira las estructuras vacias de interfaces y grupos de infraestructura.
-- Los identificadores de activo, contextos y asignaciones de IP permanecen.
SET XACT_ABORT ON;

BEGIN TRY
    BEGIN TRANSACTION;

    IF OBJECT_ID(N'dbo.catdInterfaces', N'U') IS NULL
       OR OBJECT_ID(N'dbo.catdInterfazIdentificadorFuente', N'U') IS NULL
       OR OBJECT_ID(N'dbo.catcGruposInfraestructura', N'U') IS NULL
       OR OBJECT_ID(N'dbo.catdActivoGrupo', N'U') IS NULL
        THROW 52901, 'Falta una de las tablas de interfaces o grupos.', 1;

    IF EXISTS (SELECT 1 FROM dbo.catdInterfaces WITH (TABLOCKX, HOLDLOCK))
       OR EXISTS (SELECT 1 FROM dbo.catdInterfazIdentificadorFuente WITH (TABLOCKX, HOLDLOCK))
       OR EXISTS (SELECT 1 FROM dbo.catcGruposInfraestructura WITH (TABLOCKX, HOLDLOCK))
       OR EXISTS (SELECT 1 FROM dbo.catdActivoGrupo WITH (TABLOCKX, HOLDLOCK))
        THROW 52902, 'Alguna tabla de interfaces o grupos contiene datos.', 1;

    IF EXISTS (SELECT 1 FROM dbo.catdActivoIP WITH (TABLOCKX, HOLDLOCK) WHERE IdInterfaz IS NOT NULL)
        THROW 52903, 'Hay asignaciones de IP vinculadas a interfaces.', 1;

    IF OBJECT_ID(N'dbo.tr_ActivoIP_Interfaz', N'TR') IS NOT NULL
        DROP TRIGGER dbo.tr_ActivoIP_Interfaz;

    DECLARE @fkInterfaz sysname;
    SELECT @fkInterfaz = fk.name
    FROM sys.foreign_keys AS fk
    WHERE fk.parent_object_id = OBJECT_ID(N'dbo.catdActivoIP')
      AND fk.referenced_object_id = OBJECT_ID(N'dbo.catdInterfaces');

    IF @fkInterfaz IS NULL
        THROW 52904, 'No se encontro la clave foranea de catdActivoIP a catdInterfaces.', 1;

    DECLARE @dropFk nvarchar(max) = N'ALTER TABLE dbo.catdActivoIP DROP CONSTRAINT ' + QUOTENAME(@fkInterfaz);
    EXEC sys.sp_executesql @dropFk;
    ALTER TABLE dbo.catdActivoIP DROP COLUMN IdInterfaz;

    DROP TABLE dbo.catdInterfazIdentificadorFuente;
    DROP TABLE dbo.catdActivoGrupo;
    DROP TABLE dbo.catdInterfaces;
    DROP TABLE dbo.catcGruposInfraestructura;

    COMMIT TRANSACTION;
END TRY
BEGIN CATCH
    IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;
    THROW;
END CATCH;
