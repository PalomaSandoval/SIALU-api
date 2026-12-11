-- Retira la asociacion de contextos de red/fuente que no tiene datos.
-- Conserva las asignaciones IP y los eventos existentes.
SET XACT_ABORT ON;
SET QUOTED_IDENTIFIER ON;
SET ANSI_NULLS ON;
SET ANSI_PADDING ON;
SET ANSI_WARNINGS ON;
SET ARITHABORT ON;
SET CONCAT_NULL_YIELDS_NULL ON;
SET NUMERIC_ROUNDABORT OFF;

BEGIN TRY
    BEGIN TRANSACTION;

    IF OBJECT_ID(N'dbo.catcContextosRed', N'U') IS NULL
       OR OBJECT_ID(N'dbo.catdContextoFuente', N'U') IS NULL
       OR COL_LENGTH(N'dbo.catdActivoIP', N'IdContextoRed') IS NULL
        THROW 53501, 'Falta una tabla o columna de contexto esperada.', 1;

    IF EXISTS (SELECT 1 FROM dbo.catcContextosRed)
       OR EXISTS (SELECT 1 FROM dbo.catdContextoFuente)
       OR EXISTS (SELECT 1 FROM dbo.catdActivoIP WHERE IdContextoRed IS NOT NULL)
        THROW 53502, 'Hay datos de contexto; no se eliminaron.', 1;

    IF EXISTS (
        SELECT 1 FROM sys.foreign_keys AS fk
        WHERE fk.referenced_object_id IN (
            OBJECT_ID(N'dbo.catcContextosRed'), OBJECT_ID(N'dbo.catdContextoFuente')
        )
        AND fk.parent_object_id NOT IN (
            OBJECT_ID(N'dbo.catdActivoIP'), OBJECT_ID(N'dbo.catdContextoFuente')
        )
    )
        THROW 53503, 'Otra tabla depende de los contextos.', 1;

    DROP INDEX IF EXISTS IX_ActivoIP_Contexto ON dbo.catdActivoIP;
    DROP INDEX IF EXISTS UX_ActivoIP_Abierta_Contexto ON dbo.catdActivoIP;
    DROP INDEX IF EXISTS UX_ActivoIP_Abierta_Texto ON dbo.catdActivoIP;

    DECLARE @fk sysname;
    SELECT @fk = fk.name
    FROM sys.foreign_keys AS fk
    JOIN sys.foreign_key_columns AS fkc ON fkc.constraint_object_id = fk.object_id
    WHERE fk.parent_object_id = OBJECT_ID(N'dbo.catdActivoIP')
      AND fkc.parent_column_id = COLUMNPROPERTY(OBJECT_ID(N'dbo.catdActivoIP'), N'IdContextoRed', 'ColumnId');
    IF @fk IS NOT NULL
    BEGIN
        DECLARE @dropSql nvarchar(max) = N'ALTER TABLE dbo.catdActivoIP DROP CONSTRAINT ' + QUOTENAME(@fk);
        EXEC sys.sp_executesql @dropSql;
    END;

    ALTER TABLE dbo.catdActivoIP DROP COLUMN IdContextoRed;

    CREATE UNIQUE INDEX UX_ActivoIP_Abierta_IPBin
        ON dbo.catdActivoIP(IPBin)
        WHERE FechaFin IS NULL AND IPBin IS NOT NULL;
    CREATE UNIQUE INDEX UX_ActivoIP_Abierta_Direccion
        ON dbo.catdActivoIP(DireccionIP)
        WHERE FechaFin IS NULL;

    DROP TABLE dbo.catdContextoFuente;
    DROP TABLE dbo.catcContextosRed;

    COMMIT TRANSACTION;
END TRY
BEGIN CATCH
    IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;
    THROW;
END CATCH;
