-- Ejecutar mediante scripts/migrate-user-extension.php en una transaccion.
SET XACT_ABORT ON;

IF OBJECT_ID(N'dbo.catcUsuarios', N'U') IS NULL
   OR OBJECT_ID(N'dbo.sp_catcUsuarios', N'P') IS NULL
   OR OBJECT_ID(N'dbo.SialuSchemaChanges', N'U') IS NULL
   OR COL_LENGTH(N'dbo.catcUsuarios', N'Extension') IS NULL
   OR COL_LENGTH(N'dbo.catcUsuarios', N'IdArea') IS NOT NULL
    THROW 54201, 'El esquema no tiene el estado esperado.', 1;

IF EXISTS (SELECT 1 FROM dbo.SialuSchemaChanges WHERE Version = N'retire-user-extension-2026-12-11-v1')
    THROW 54202, 'La migracion ya esta aplicada.', 1;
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
             Email, Intentos, Bloqueado, Uid, Fecha_Alta,
             UltimoAcceso, UltimaIP, UltimoHost, Vigente)
        VALUES
            (@IdTipoUsuario, @No_Empleado, @Nombre, @Primer_Apellido, @Segundo_Apellido,
             @Email, @Intentos, @Bloqueado, @Uid, @Fecha_Alta,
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
            Email = @Email, Intentos = @Intentos,
            Bloqueado = @Bloqueado, Uid = @Uid, Fecha_Alta = @Fecha_Alta,
            UltimoAcceso = @UltimoAcceso, UltimaIP = @UltimaIP, UltimoHost = @UltimoHost
        WHERE IdUsuario = @IdUsuario;
        SELECT @@ROWCOUNT AS FilasAfectadas;
    END
    ELSE IF @Accion = 4
        SELECT IdUsuario, IdTipoUsuario, No_Empleado, Nombre, Primer_Apellido,
            Segundo_Apellido, Email, Intentos, Bloqueado, Uid,
            Fecha_Alta, UltimoAcceso, UltimaIP, UltimoHost, Vigente
        FROM dbo.catcUsuarios ORDER BY IdUsuario;
    ELSE IF @Accion = 5
        SELECT IdUsuario, IdTipoUsuario, No_Empleado, Nombre, Primer_Apellido,
            Segundo_Apellido, Email, Intentos, Bloqueado, Uid,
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
            a.Email, a.Intentos, a.Bloqueado, a.Uid,
            a.Fecha_Alta, a.Vigente, b.Vigente AS TipoUsuarioVigente
        FROM dbo.catcUsuarios AS a
        JOIN dbo.catcTiposUsuarios AS b ON b.IdTipoUsuario = a.IdTipoUsuario
        WHERE a.Uid = @Uid;
    ELSE
        THROW 50001, 'Accion no valida para sp_catcUsuarios.', 1;
END;
GO

ALTER TABLE dbo.catcUsuarios DROP COLUMN Extension;
INSERT INTO dbo.SialuSchemaChanges (Version) VALUES (N'retire-user-extension-2026-12-11-v1');
GO
