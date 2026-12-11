-- El catalogo institucional de zonas de red no se utiliza.
-- Conserva las zonas origen/destino de los eventos Palo Alto.
SET XACT_ABORT ON;
SET QUOTED_IDENTIFIER ON;
SET ANSI_NULLS ON;

BEGIN TRY
    BEGIN TRANSACTION;

    IF OBJECT_ID(N'dbo.catcZonasRed', N'U') IS NULL
       OR COL_LENGTH(N'dbo.catdActivos', N'IdZonaRed') IS NULL
       OR OBJECT_ID(N'dbo.sp_catdActivos', N'P') IS NULL
       OR OBJECT_ID(N'dbo.sp_catcZonasRed', N'P') IS NULL
        THROW 53601, 'Faltan objetos esperados del catalogo de zonas.', 1;

    IF EXISTS (SELECT 1 FROM dbo.catcZonasRed)
       OR EXISTS (SELECT 1 FROM dbo.catdActivos WHERE IdZonaRed IS NOT NULL)
        THROW 53602, 'Hay zonas asignadas; no se elimino el catalogo.', 1;

    IF EXISTS (
        SELECT 1 FROM sys.foreign_keys
        WHERE referenced_object_id = OBJECT_ID(N'dbo.catcZonasRed')
          AND parent_object_id <> OBJECT_ID(N'dbo.catdActivos')
    )
        THROW 53603, 'Otra tabla depende de las zonas de red.', 1;

    DECLARE @definition nvarchar(max) = OBJECT_DEFINITION(OBJECT_ID(N'dbo.sp_catdActivos'));
    IF CHARINDEX(N'CREATE', @definition) = 0
       OR CHARINDEX(N'@IdZonaRed int = NULL,', @definition) = 0
       OR CHARINDEX(N'[IdZonaRed] = @IdZonaRed', @definition) = 0
        THROW 53604, 'El procedimiento de activos tiene una definicion inesperada.', 1;

    SET @definition = STUFF(@definition, CHARINDEX(N'CREATE', @definition), 6, N'ALTER');
    SET @definition = REPLACE(@definition, N'    @IdZonaRed int = NULL,' + CHAR(13) + CHAR(10), N'');
    SET @definition = REPLACE(@definition, N', [IdZonaRed]', N'');
    SET @definition = REPLACE(@definition, N', @IdZonaRed', N'');
    SET @definition = REPLACE(@definition,
        N'[IdCampus] = @IdCampus,' + CHAR(13) + CHAR(10) + N'            [IdZonaRed] = @IdZonaRed',
        N'[IdCampus] = @IdCampus');
    IF CHARINDEX(N'IdZonaRed', @definition) > 0
        THROW 53605, 'No se pudo retirar IdZonaRed del procedimiento de activos.', 1;
    EXEC sys.sp_executesql @definition;

    DECLARE @fk sysname;
    SELECT @fk = fk.name
    FROM sys.foreign_keys AS fk
    JOIN sys.foreign_key_columns AS fkc ON fkc.constraint_object_id = fk.object_id
    WHERE fk.parent_object_id = OBJECT_ID(N'dbo.catdActivos')
      AND fkc.parent_column_id = COLUMNPROPERTY(OBJECT_ID(N'dbo.catdActivos'), N'IdZonaRed', 'ColumnId');
    IF @fk IS NOT NULL
    BEGIN
        DECLARE @dropSql nvarchar(max) = N'ALTER TABLE dbo.catdActivos DROP CONSTRAINT ' + QUOTENAME(@fk);
        EXEC sys.sp_executesql @dropSql;
    END;

    ALTER TABLE dbo.catdActivos DROP COLUMN IdZonaRed;
    DROP PROCEDURE dbo.sp_catcZonasRed;
    DROP TABLE dbo.catcZonasRed;

    COMMIT TRANSACTION;
END TRY
BEGIN CATCH
    IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;
    THROW;
END CATCH;
