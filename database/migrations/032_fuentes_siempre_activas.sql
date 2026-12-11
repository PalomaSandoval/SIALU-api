-- Las fuentes son permanentes: se crean activas y no se pueden desactivar.
SET XACT_ABORT ON;

IF EXISTS (SELECT 1 FROM dbo.catcFuentes WHERE Vigente <> 1)
    THROW 53201, 'Hay fuentes inactivas; revisar antes de aplicar esta migracion.', 1;

IF NOT EXISTS (SELECT 1 FROM sys.check_constraints WHERE parent_object_id = OBJECT_ID(N'dbo.catcFuentes') AND name = N'CK_catcFuentes_SiempreActivas')
    ALTER TABLE dbo.catcFuentes WITH CHECK ADD CONSTRAINT CK_catcFuentes_SiempreActivas CHECK (Vigente = 1);
GO

CREATE OR ALTER PROCEDURE dbo.sp_catcFuentes
    @Accion int,
    @IdFuente smallint = NULL,
    @Nombre nvarchar(100) = NULL,
    @Fabricante nvarchar(100) = NULL,
    @OrigenDatos nvarchar(200) = NULL,
    @MetodoIntegracion varchar(20) = NULL,
    @VersionFuente nvarchar(50) = NULL,
    @ZonaHoraria nvarchar(64) = NULL,
    @DiasRetencionRaw int = NULL,
    @DiasRetencionEventos int = NULL,
    @Responsable nvarchar(150) = NULL,
    @ParametrosJson nvarchar(max) = NULL,
    @Vigente bit = NULL
AS
BEGIN
    SET NOCOUNT ON;
    SET XACT_ABORT ON;

    IF @Accion IS NULL OR @Accion NOT IN (1, 3, 4, 5)
        THROW 53202, 'Accion no valida para sp_catcFuentes.', 1;
    IF @Accion IN (3, 5) AND @IdFuente IS NULL
        THROW 53203, 'IdFuente es obligatorio.', 1;

    IF @Accion IN (1, 3)
    BEGIN
        SET @Nombre = NULLIF(LTRIM(RTRIM(@Nombre)), N'');
        SET @Fabricante = NULLIF(LTRIM(RTRIM(@Fabricante)), N'');
        SET @OrigenDatos = NULLIF(LTRIM(RTRIM(@OrigenDatos)), N'');
        SET @MetodoIntegracion = NULLIF(LTRIM(RTRIM(@MetodoIntegracion)), N'');
        SET @VersionFuente = NULLIF(LTRIM(RTRIM(@VersionFuente)), N'');
        SET @ZonaHoraria = NULLIF(LTRIM(RTRIM(@ZonaHoraria)), N'');
        SET @Responsable = NULLIF(LTRIM(RTRIM(@Responsable)), N'');
        SET @ParametrosJson = NULLIF(LTRIM(RTRIM(@ParametrosJson)), N'');
        IF @Nombre IS NULL OR @MetodoIntegracion IS NULL
            THROW 53204, 'Nombre y MetodoIntegracion son obligatorios.', 1;
        IF @Accion = 3 AND @ZonaHoraria IS NULL
            THROW 53205, 'ZonaHoraria es obligatoria al actualizar.', 1;
    END;

    IF @Accion = 1
    BEGIN
        IF @Vigente = 0
            THROW 53206, 'Las fuentes no pueden crearse inactivas.', 1;
        INSERT INTO dbo.catcFuentes
            (Nombre, Fabricante, OrigenDatos, MetodoIntegracion, VersionFuente, ZonaHoraria,
             DiasRetencionRaw, DiasRetencionEventos, Responsable, ParametrosJson, Vigente)
        VALUES
            (@Nombre, @Fabricante, @OrigenDatos, @MetodoIntegracion, @VersionFuente,
             COALESCE(@ZonaHoraria, N'UTC'), @DiasRetencionRaw, @DiasRetencionEventos,
             @Responsable, @ParametrosJson, 1);
        SELECT CAST(SCOPE_IDENTITY() AS smallint) AS IdFuente;
        RETURN;
    END;

    IF @Accion = 3
    BEGIN
        UPDATE dbo.catcFuentes
           SET Nombre = @Nombre, Fabricante = @Fabricante, OrigenDatos = @OrigenDatos,
               MetodoIntegracion = @MetodoIntegracion, VersionFuente = @VersionFuente,
               ZonaHoraria = @ZonaHoraria, DiasRetencionRaw = @DiasRetencionRaw,
               DiasRetencionEventos = @DiasRetencionEventos, Responsable = @Responsable,
               ParametrosJson = @ParametrosJson
         WHERE IdFuente = @IdFuente;
        SELECT @@ROWCOUNT AS FilasAfectadas;
        RETURN;
    END;

    IF @Accion = 4
    BEGIN
        SELECT IdFuente, Nombre, Fabricante, OrigenDatos, MetodoIntegracion, VersionFuente,
               ZonaHoraria, DiasRetencionRaw, DiasRetencionEventos, Responsable, ParametrosJson, Vigente
        FROM dbo.catcFuentes
        WHERE @Vigente IS NULL OR Vigente = @Vigente
        ORDER BY IdFuente;
        RETURN;
    END;

    SELECT IdFuente, Nombre, Fabricante, OrigenDatos, MetodoIntegracion, VersionFuente,
           ZonaHoraria, DiasRetencionRaw, DiasRetencionEventos, Responsable, ParametrosJson, Vigente
    FROM dbo.catcFuentes
    WHERE IdFuente = @IdFuente;
END;
GO
