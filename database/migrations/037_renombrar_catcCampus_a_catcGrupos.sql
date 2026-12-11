-- Renombra solo la tabla. IdCampus, sp_catcCampus y el contrato de API
-- se conservan para mantener las relaciones y consultas actuales.
SET XACT_ABORT ON;
SET ANSI_NULLS ON;
SET QUOTED_IDENTIFIER ON;

BEGIN TRY
    BEGIN TRANSACTION;

    IF OBJECT_ID(N'dbo.catcCampus', N'U') IS NULL
       OR OBJECT_ID(N'dbo.catcGrupos', N'U') IS NOT NULL
       OR OBJECT_ID(N'dbo.sp_catcCampus', N'P') IS NULL
        THROW 53701, 'El esquema de campus no tiene el estado esperado.', 1;

    DECLARE @tableId int = OBJECT_ID(N'dbo.catcCampus', N'U');
    DECLARE @definition nvarchar(max) = OBJECT_DEFINITION(OBJECT_ID(N'dbo.sp_catcCampus'));
    IF CHARINDEX(N'CREATE', @definition) = 0
       OR CHARINDEX(N'[dbo].[catcCampus]', @definition) = 0
        THROW 53702, 'El procedimiento de campus tiene una definicion inesperada.', 1;

    SET @definition = STUFF(@definition, CHARINDEX(N'CREATE', @definition), 6, N'ALTER');
    SET @definition = REPLACE(@definition, N'[dbo].[catcCampus]', N'[dbo].[catcGrupos]');
    IF CHARINDEX(N'[dbo].[catcCampus]', @definition) > 0
        THROW 53703, 'No se pudo actualizar la referencia al catalogo.', 1;

    EXEC sys.sp_rename @objname = N'dbo.catcCampus', @newname = N'catcGrupos', @objtype = N'OBJECT';
    EXEC sys.sp_executesql @definition;

    IF OBJECT_ID(N'dbo.catcGrupos', N'U') <> @tableId
        THROW 53704, 'El renombrado no conservo la tabla original.', 1;

    COMMIT TRANSACTION;
END TRY
BEGIN CATCH
    IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;
    THROW;
END CATCH;
