-- Se ejecuta por lotes GO dentro de una transaccion mediante
-- scripts/migrate-unused-catalog-fields.php. No elimina filas.
SET XACT_ABORT ON;

IF OBJECT_ID(N'dbo.catcFuentes', N'U') IS NULL
   OR OBJECT_ID(N'dbo.catcUsuarios', N'U') IS NULL
   OR OBJECT_ID(N'dbo.sp_catcFuentes', N'P') IS NULL
   OR OBJECT_ID(N'dbo.sp_catcUsuarios', N'P') IS NULL
   OR OBJECT_ID(N'dbo.SialuSchemaChanges', N'U') IS NULL
   OR COL_LENGTH(N'dbo.catcFuentes', N'ParametrosJson') IS NULL
   OR COL_LENGTH(N'dbo.catcUsuarios', N'IdArea') IS NULL
    THROW 54101, 'El esquema no tiene el estado esperado.', 1;

IF EXISTS (SELECT 1 FROM dbo.SialuSchemaChanges WHERE Version = N'retire-unused-catalog-fields-2026-12-11-v1')
    THROW 54102, 'La migracion ya esta aplicada.', 1;

IF EXISTS (SELECT 1 FROM dbo.catcFuentes WITH (TABLOCKX, HOLDLOCK) WHERE ParametrosJson IS NOT NULL)
   OR EXISTS (SELECT 1 FROM dbo.catcUsuarios WITH (TABLOCKX, HOLDLOCK) WHERE IdArea IS NOT NULL)
    THROW 54103, 'Una columna por retirar contiene datos.', 1;

IF NOT EXISTS (SELECT 1 FROM sys.check_constraints WHERE parent_object_id = OBJECT_ID(N'dbo.catcFuentes') AND name = N'CK_catcFuentes_Json')
   OR NOT EXISTS (SELECT 1 FROM sys.foreign_keys WHERE parent_object_id = OBJECT_ID(N'dbo.catcUsuarios') AND name = N'FK_catcUsuarios_catcAreas')
    THROW 54104, 'La restriccion o clave foranea tiene un nombre inesperado.', 1;
GO

CREATE OR ALTER PROCEDURE dbo.sp_catcFuentes
    @Accion int,
    @IdFuente smallint = NULL,
    @Nombre nvarchar(100) = NULL,
    @Fabricante nvarchar(100) = NULL,
    @OrigenDatos nvarchar(200) = NULL,
    @MetodoIntegracion varchar(20) = NULL,
    @ZonaHoraria nvarchar(64) = NULL,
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
        SET @ZonaHoraria = NULLIF(LTRIM(RTRIM(@ZonaHoraria)), N'');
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
            (Nombre, Fabricante, OrigenDatos, MetodoIntegracion, ZonaHoraria, Vigente)
        VALUES
            (@Nombre, @Fabricante, @OrigenDatos, @MetodoIntegracion,
             COALESCE(@ZonaHoraria, N'UTC'), 1);
        SELECT CAST(SCOPE_IDENTITY() AS smallint) AS IdFuente;
        RETURN;
    END;

    IF @Accion = 3
    BEGIN
        UPDATE dbo.catcFuentes
           SET Nombre = @Nombre, Fabricante = @Fabricante, OrigenDatos = @OrigenDatos,
               MetodoIntegracion = @MetodoIntegracion, ZonaHoraria = @ZonaHoraria
         WHERE IdFuente = @IdFuente;
        SELECT @@ROWCOUNT AS FilasAfectadas;
        RETURN;
    END;

    IF @Accion = 4
    BEGIN
        SELECT IdFuente, Nombre, Fabricante, OrigenDatos, MetodoIntegracion,
               ZonaHoraria, Vigente
        FROM dbo.catcFuentes
        WHERE @Vigente IS NULL OR Vigente = @Vigente
        ORDER BY IdFuente;
        RETURN;
    END;

    SELECT IdFuente, Nombre, Fabricante, OrigenDatos, MetodoIntegracion,
           ZonaHoraria, Vigente
    FROM dbo.catcFuentes
    WHERE IdFuente = @IdFuente;
END;
GO

CREATE OR ALTER PROCEDURE dbo.sp_catcUsuarios
    @Accion int,
    @IdUsuario int = NULL,
    @IdTipoUsuario int = NULL,
    @No_Empleado int = NULL,
    @Nombre varchar(50) = NULL,
    @Primer_Apellido varchar(50) = NULL,
    @Segundo_Apellido varchar(50) = NULL,
    @Email varchar(50) = NULL,
    @Extension int = NULL,
    @Intentos int = NULL,
    @Bloqueado bit = NULL,
    @Uid varchar(50) = NULL,
    @Fecha_Alta smalldatetime = NULL,
    @UltimoAcceso smalldatetime = NULL,
    @UltimaIP varchar(45) = NULL,
    @UltimoHost varchar(80) = NULL,
    @Vigente bit = NULL
AS
BEGIN
    SET NOCOUNT ON;

    IF @Accion = 1
    BEGIN
        INSERT INTO dbo.catcUsuarios
            (IdTipoUsuario, No_Empleado, Nombre, Primer_Apellido, Segundo_Apellido,
             Email, Extension, Intentos, Bloqueado, Uid, Fecha_Alta,
             UltimoAcceso, UltimaIP, UltimoHost, Vigente)
        VALUES
            (@IdTipoUsuario, @No_Empleado, @Nombre, @Primer_Apellido, @Segundo_Apellido,
             @Email, @Extension, @Intentos, @Bloqueado, @Uid, @Fecha_Alta,
             @UltimoAcceso, @UltimaIP, @UltimoHost, @Vigente);
        SELECT CAST(SCOPE_IDENTITY() AS int) AS IdUsuario;
    END
    ELSE IF @Accion = 2
    BEGIN
        UPDATE dbo.catcUsuarios SET Vigente = 0 WHERE IdUsuario = @IdUsuario;
        SELECT @@ROWCOUNT AS FilasAfectadas;
    END
    ELSE IF @Accion = 3
    BEGIN
        UPDATE dbo.catcUsuarios SET IdTipoUsuario = @IdTipoUsuario,
            No_Empleado = @No_Empleado, Nombre = @Nombre,
            Primer_Apellido = @Primer_Apellido, Segundo_Apellido = @Segundo_Apellido,
            Email = @Email, Extension = @Extension, Intentos = @Intentos,
            Bloqueado = @Bloqueado, Uid = @Uid, Fecha_Alta = @Fecha_Alta,
            UltimoAcceso = @UltimoAcceso, UltimaIP = @UltimaIP, UltimoHost = @UltimoHost
        WHERE IdUsuario = @IdUsuario;
        SELECT @@ROWCOUNT AS FilasAfectadas;
    END
    ELSE IF @Accion = 4
        SELECT IdUsuario, IdTipoUsuario, No_Empleado, Nombre, Primer_Apellido,
            Segundo_Apellido, Email, Extension, Intentos, Bloqueado, Uid,
            Fecha_Alta, UltimoAcceso, UltimaIP, UltimoHost, Vigente
        FROM dbo.catcUsuarios ORDER BY IdUsuario;
    ELSE IF @Accion = 5
        SELECT IdUsuario, IdTipoUsuario, No_Empleado, Nombre, Primer_Apellido,
            Segundo_Apellido, Email, Extension, Intentos, Bloqueado, Uid,
            Fecha_Alta, UltimoAcceso, UltimaIP, UltimoHost, Vigente
        FROM dbo.catcUsuarios WHERE IdUsuario = @IdUsuario;
    ELSE IF @Accion = 6
    BEGIN
        UPDATE dbo.catcUsuarios SET Vigente = 1 WHERE IdUsuario = @IdUsuario;
        SELECT @@ROWCOUNT AS FilasAfectadas;
    END
    ELSE IF @Accion = 7
        SELECT TOP (1) a.IdUsuario, a.IdTipoUsuario, b.Descripcion AS TipoUsuario,
            a.No_Empleado, a.Nombre, a.Primer_Apellido, a.Segundo_Apellido,
            a.Email, a.Extension, a.Intentos, a.Bloqueado, a.Uid,
            a.Fecha_Alta, a.Vigente, b.Vigente AS TipoUsuarioVigente
        FROM dbo.catcUsuarios AS a
        JOIN dbo.catcTiposUsuarios AS b ON b.IdTipoUsuario = a.IdTipoUsuario
        WHERE a.Uid = @Uid;
    ELSE
        THROW 50001, 'Accion no valida para sp_catcUsuarios.', 1;
END;
GO

ALTER TABLE dbo.catcFuentes DROP CONSTRAINT CK_catcFuentes_Json;
ALTER TABLE dbo.catcUsuarios DROP CONSTRAINT FK_catcUsuarios_catcAreas;
ALTER TABLE dbo.catcFuentes DROP COLUMN ParametrosJson;
ALTER TABLE dbo.catcUsuarios DROP COLUMN IdArea;
INSERT INTO dbo.SialuSchemaChanges (Version) VALUES (N'retire-unused-catalog-fields-2026-12-11-v1');
GO
