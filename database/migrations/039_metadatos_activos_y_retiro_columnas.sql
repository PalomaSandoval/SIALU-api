-- Se ejecuta por lotes GO dentro de una sola transaccion mediante
-- scripts/migrate-asset-metadata-cleanup.php. No borra filas.
SET XACT_ABORT ON;

IF OBJECT_ID(N'dbo.catdActivos', N'U') IS NULL
   OR OBJECT_ID(N'dbo.catdProveedoresServicio', N'U') IS NULL
   OR OBJECT_ID(N'dbo.movcSesiones', N'U') IS NULL
   OR OBJECT_ID(N'dbo.movdEventos', N'U') IS NULL
   OR OBJECT_ID(N'dbo.sp_catdActivos', N'P') IS NULL
   OR OBJECT_ID(N'dbo.sp_MantenerProveedorServicio', N'P') IS NULL
   OR OBJECT_ID(N'dbo.sp_movcSesiones', N'P') IS NULL
   OR OBJECT_ID(N'dbo.vwEventosDetalle', N'V') IS NULL
   OR COL_LENGTH(N'dbo.catdActivos', N'Servicio') IS NULL
   OR COL_LENGTH(N'dbo.catdActivos', N'AreaResponsable') IS NULL
   OR COL_LENGTH(N'dbo.catdProveedoresServicio', N'Procedimiento') IS NULL
   OR COL_LENGTH(N'dbo.movcSesiones', N'MAC') IS NULL
   OR COL_LENGTH(N'dbo.movdEventos', N'IdActivoDestino') IS NULL
   OR OBJECT_ID(N'dbo.SialuSchemaChanges', N'U') IS NULL
    THROW 53901, 'El esquema no tiene el estado esperado.', 1;

IF EXISTS (SELECT 1 FROM dbo.SialuSchemaChanges WHERE Version = N'asset-metadata-cleanup-2026-12-11-v1')
    THROW 53902, 'La migracion ya esta aplicada.', 1;

IF EXISTS (SELECT 1 FROM dbo.catdActivos WITH (TABLOCKX, HOLDLOCK) WHERE Servicio IS NOT NULL OR AreaResponsable IS NOT NULL)
   OR EXISTS (SELECT 1 FROM dbo.catdProveedoresServicio WITH (TABLOCKX, HOLDLOCK) WHERE Procedimiento IS NOT NULL)
   OR EXISTS (SELECT 1 FROM dbo.movcSesiones WITH (TABLOCKX, HOLDLOCK) WHERE MAC IS NOT NULL)
   OR EXISTS (SELECT 1 FROM dbo.movdEventos WITH (TABLOCKX, HOLDLOCK) WHERE IdActivoDestino IS NOT NULL)
    THROW 53903, 'Una columna por retirar contiene datos.', 1;

IF NOT EXISTS (SELECT 1 FROM sys.foreign_keys WHERE parent_object_id=OBJECT_ID(N'dbo.movdEventos') AND name=N'FK_movdEventos_ActivoDest')
   OR NOT EXISTS (SELECT 1 FROM sys.indexes WHERE object_id=OBJECT_ID(N'dbo.movdEventos') AND name=N'IX_movdEventos_ActivoDestino')
    THROW 53904, 'La clave o el indice del activo destino tienen un nombre inesperado.', 1;
GO

CREATE OR ALTER PROCEDURE dbo.sp_catdActivos
    @Accion int,
    @IdActivo int = NULL,
    @Nombre nvarchar(150) = NULL,
    @Hostname nvarchar(255) = NULL,
    @Responsable nvarchar(150) = NULL,
    @Descripcion nvarchar(500) = NULL,
    @FechaAlta datetime2(3) = NULL,
    @FechaBaja datetime2(3) = NULL,
    @IdArea int = NULL,
    @IdCampus int = NULL,
    @Vigente bit = NULL
AS
BEGIN
    SET NOCOUNT ON;
    SET XACT_ABORT ON;

    IF @Accion IS NULL OR @Accion NOT IN (1, 2, 3, 4, 5, 6)
        THROW 50001, 'Accion no valida para sp_catdActivos.', 1;
    IF @Accion IN (2, 3, 5, 6) AND @IdActivo IS NULL
        THROW 50002, 'IdActivo es obligatorio.', 1;

    IF @Accion IN (1, 3)
    BEGIN
        SET @Nombre = NULLIF(LTRIM(RTRIM(@Nombre)), N'');
        IF @Nombre IS NULL THROW 50002, 'Nombre es obligatorio.', 1;
        SET @Hostname = NULLIF(LTRIM(RTRIM(@Hostname)), N'');
        SET @Responsable = NULLIF(LTRIM(RTRIM(@Responsable)), N'');
        SET @Descripcion = NULLIF(LTRIM(RTRIM(@Descripcion)), N'');
    END;

    IF @Accion = 1
    BEGIN
        INSERT INTO dbo.catdActivos (Nombre, Hostname, Responsable, Descripcion, FechaAlta, FechaBaja, IdArea, IdCampus, Vigente)
        VALUES (@Nombre, @Hostname, @Responsable, @Descripcion, COALESCE(@FechaAlta, SYSUTCDATETIME()),
                CASE WHEN COALESCE(@Vigente, 1) = 0 THEN COALESCE(@FechaBaja, SYSUTCDATETIME()) ELSE NULL END,
                @IdArea, @IdCampus, COALESCE(@Vigente, 1));
        SELECT CAST(SCOPE_IDENTITY() AS int) AS IdActivo;
        RETURN;
    END;

    IF @Accion = 2
    BEGIN
        UPDATE dbo.catdActivos SET Vigente = 0, FechaBaja = COALESCE(FechaBaja, SYSUTCDATETIME())
        WHERE IdActivo = @IdActivo;
        SELECT @@ROWCOUNT AS FilasAfectadas;
        RETURN;
    END;

    IF @Accion = 3
    BEGIN
        UPDATE dbo.catdActivos SET Nombre = @Nombre, Hostname = @Hostname,
            Responsable = @Responsable, Descripcion = @Descripcion,
            IdArea = @IdArea, IdCampus = @IdCampus
        WHERE IdActivo = @IdActivo;
        SELECT @@ROWCOUNT AS FilasAfectadas;
        RETURN;
    END;

    IF @Accion = 4
    BEGIN
        SELECT IdActivo, Nombre, Hostname, Responsable, Descripcion, FechaAlta, FechaBaja, Vigente, IdArea, IdCampus
        FROM dbo.catdActivos WHERE @Vigente IS NULL OR Vigente = @Vigente ORDER BY IdActivo;
        RETURN;
    END;

    IF @Accion = 5
    BEGIN
        SELECT IdActivo, Nombre, Hostname, Responsable, Descripcion, FechaAlta, FechaBaja, Vigente, IdArea, IdCampus
        FROM dbo.catdActivos WHERE IdActivo = @IdActivo;
        RETURN;
    END;

    IF @Accion = 6
    BEGIN
        UPDATE dbo.catdActivos SET Vigente = 1, FechaBaja = NULL WHERE IdActivo = @IdActivo;
        SELECT @@ROWCOUNT AS FilasAfectadas;
    END;
END;
GO

CREATE OR ALTER PROCEDURE dbo.sp_MantenerProveedorServicio
    @Accion tinyint,
    @IdProveedor int,
    @Nombre nvarchar(100) = NULL
AS
BEGIN
    SET NOCOUNT ON;
    SET XACT_ABORT ON;
    IF @Accion IS NULL OR @Accion <> 3 OR @IdProveedor IS NULL OR @IdProveedor <= 0
        THROW 52300, 'El proveedor solo admite actualizacion (Accion=3).', 1;
    SET @Nombre = NULLIF(LTRIM(RTRIM(@Nombre)), N'');
    IF @Nombre IS NULL THROW 52301, 'Nombre del proveedor obligatorio.', 1;
    IF EXISTS (SELECT 1 FROM dbo.catdProveedoresServicio WHERE Nombre = @Nombre AND IdProveedor <> @IdProveedor)
        THROW 52302, 'Ya existe otro proveedor con ese nombre.', 1;
    UPDATE dbo.catdProveedoresServicio SET Nombre = @Nombre
    WHERE IdProveedor = @IdProveedor AND Vigente = 1;
    SELECT @@ROWCOUNT AS FilasAfectadas;
END;
GO

CREATE OR ALTER PROCEDURE dbo.sp_movcSesiones
    @Accion int,
    @IdSesion int = NULL,
    @IdUsuario int = NULL,
    @IP varchar(45) = NULL,
    @HOST varchar(80) = NULL,
    @Fecha_Inicio datetime = NULL,
    @Fecha_Fin datetime = NULL,
    @TiempoSesion int = NULL,
    @Estatus_Sesion varchar(50) = NULL
AS
BEGIN
    SET NOCOUNT ON;
    IF @Accion = 1
    BEGIN
        INSERT INTO dbo.movcSesiones (IdUsuario, IP, HOST, Fecha_Inicio, Fecha_Fin, TiempoSesion, Estatus_Sesion)
        VALUES (@IdUsuario, @IP, @HOST, GETDATE(), NULL, 0, 'ACTIVA');
        DECLARE @NuevoIdSesion int = SCOPE_IDENTITY();
        SELECT * FROM dbo.movcSesiones WHERE IdSesion = @NuevoIdSesion;
    END
    ELSE IF @Accion = 2
        DELETE FROM dbo.movcSesiones WHERE IdSesion = @IdSesion;
    ELSE IF @Accion = 3
        UPDATE dbo.movcSesiones SET IdUsuario = @IdUsuario, IP = @IP, HOST = @HOST,
            Fecha_Inicio = @Fecha_Inicio, Fecha_Fin = @Fecha_Fin,
            TiempoSesion = @TiempoSesion, Estatus_Sesion = @Estatus_Sesion
        WHERE IdSesion = @IdSesion;
    ELSE IF @Accion = 5
        SELECT IdSesion, IdUsuario, IP, HOST, Fecha_Inicio, Fecha_Fin, TiempoSesion, Estatus_Sesion
        FROM dbo.movcSesiones WHERE IdSesion = @IdSesion;
    ELSE IF @Accion = 6
    BEGIN
        UPDATE dbo.movcSesiones SET Fecha_Fin = GETDATE(),
            TiempoSesion = DATEDIFF(MINUTE, Fecha_Inicio, GETDATE()), Estatus_Sesion = 'CERRADA'
        WHERE IdSesion = @IdSesion AND Estatus_Sesion = 'ACTIVA';
        SELECT * FROM dbo.movcSesiones WHERE IdSesion = @IdSesion;
    END
    ELSE IF @Accion = 7
    BEGIN
        UPDATE dbo.movcSesiones SET Fecha_Fin = GETDATE(),
            TiempoSesion = DATEDIFF(MINUTE, Fecha_Inicio, GETDATE()), Estatus_Sesion = 'EXPIRADA'
        WHERE IdSesion = @IdSesion AND Estatus_Sesion = 'ACTIVA';
        SELECT IdSesion, IdUsuario, IP, HOST, Fecha_Inicio, Fecha_Fin, TiempoSesion, Estatus_Sesion
        FROM dbo.movcSesiones WHERE IdSesion = @IdSesion;
    END
END;
GO

CREATE OR ALTER VIEW dbo.vwEventosDetalle AS
    SELECT e.FechaEvento, e.IdEvento, f.Nombre AS Fuente,
           t.Dominio, t.Nombre AS TipoEvento,
           s.Nombre AS Severidad, s.Nivel AS NivelSeveridad,
           ac.Nombre AS Accion, ac.Resultado AS ResultadoAccion,
           ao.Nombre AS ActivoOrigen,
           e.IPOrigen, e.IPDestino, e.Descripcion
    FROM dbo.movdEventos AS e
    JOIN dbo.catcFuentes AS f ON f.IdFuente = e.IdFuente
    JOIN dbo.catdTipoEventos AS t ON t.IdTipoEvento = e.IdTipoEvento
    JOIN dbo.catcSeveridad AS s ON s.IdSeveridad = e.IdSeveridad
    LEFT JOIN dbo.catcAcciones AS ac ON ac.IdAccion = e.IdAccion
    LEFT JOIN dbo.catdActivos AS ao ON ao.IdActivo = e.IdActivoOrigen;
GO

ALTER TABLE dbo.movdEventos DROP CONSTRAINT FK_movdEventos_ActivoDest;
DROP INDEX IX_movdEventos_ActivoDestino ON dbo.movdEventos;
ALTER TABLE dbo.catdActivos DROP COLUMN Servicio, AreaResponsable;
ALTER TABLE dbo.catdProveedoresServicio DROP COLUMN Procedimiento;
ALTER TABLE dbo.movcSesiones DROP COLUMN MAC;
ALTER TABLE dbo.movdEventos DROP COLUMN IdActivoDestino;
INSERT INTO dbo.SialuSchemaChanges (Version) VALUES (N'asset-metadata-cleanup-2026-12-11-v1');
GO
