-- Ejecutar mediante scripts/migrate-role-display-name.php en una transaccion (--check / --apply).
--
-- Agrega catcTiposUsuarios.NombreVisible: el nombre que ve la gente, editable.
-- Descripcion sigue siendo la clave tecnica (ADMINISTRADOR, CONSULTA) que usan la autenticacion
-- (sp_catcUsuarios accion 7), los middleware de rol y la autorizacion; desde esta version ya no se
-- modifica despues del alta: la accion 3 solo cambia NombreVisible.
SET XACT_ABORT ON;

IF OBJECT_ID(N'dbo.catcTiposUsuarios', N'U') IS NULL
   OR OBJECT_ID(N'dbo.sp_catcTiposUsuarios', N'P') IS NULL
   OR OBJECT_ID(N'dbo.SialuSchemaChanges', N'U') IS NULL
   OR COL_LENGTH(N'dbo.catcTiposUsuarios', N'Descripcion') IS NULL
   OR COL_LENGTH(N'dbo.catcTiposUsuarios', N'NombreVisible') IS NOT NULL
    THROW 54301, 'El esquema no tiene el estado esperado.', 1;

IF EXISTS (SELECT 1 FROM dbo.SialuSchemaChanges WHERE Version = N'role-display-name-2026-12-14-v1')
    THROW 54302, 'La migracion ya esta aplicada.', 1;
GO

ALTER TABLE dbo.catcTiposUsuarios ADD NombreVisible varchar(50) NULL;
GO

UPDATE dbo.catcTiposUsuarios SET NombreVisible = Descripcion WHERE NombreVisible IS NULL;

IF EXISTS (SELECT 1 FROM dbo.catcTiposUsuarios WHERE NombreVisible IS NULL OR NombreVisible <> Descripcion)
    THROW 54303, 'NombreVisible no quedo inicializado con Descripcion.', 1;
GO

CREATE OR ALTER PROCEDURE dbo.sp_catcTiposUsuarios
    @Accion int,
    @IdTipoUsuario int = NULL,
    @Descripcion varchar(50) = NULL,
    @NombreVisible varchar(50) = NULL,
    @Vigente bit = NULL
AS
BEGIN
    SET NOCOUNT ON;

    -- 1. Alta: Descripcion es la clave tecnica; sin nombre visible se usa la clave.
    IF @Accion = 1
    BEGIN
        INSERT INTO dbo.catcTiposUsuarios (Descripcion, NombreVisible, Vigente)
        VALUES (@Descripcion, COALESCE(NULLIF(LTRIM(RTRIM(@NombreVisible)), ''), @Descripcion), @Vigente);
        SELECT CAST(SCOPE_IDENTITY() AS int) AS IdTipoUsuario;
        RETURN;
    END;

    -- 2. Baja logica.
    IF @Accion = 2
    BEGIN
        UPDATE dbo.catcTiposUsuarios SET Vigente = 0 WHERE IdTipoUsuario = @IdTipoUsuario;
        SELECT @@ROWCOUNT AS FilasAfectadas;
        RETURN;
    END;

    -- 3. Modificacion: solo el nombre visible. La clave tecnica (Descripcion) y Vigente no cambian.
    IF @Accion = 3
    BEGIN
        IF NULLIF(LTRIM(RTRIM(@NombreVisible)), '') IS NULL
            THROW 50002, 'El nombre visible es obligatorio.', 1;
        UPDATE dbo.catcTiposUsuarios SET NombreVisible = LTRIM(RTRIM(@NombreVisible))
        WHERE IdTipoUsuario = @IdTipoUsuario;
        SELECT @@ROWCOUNT AS FilasAfectadas;
        RETURN;
    END;

    -- 4. Consulta general.
    IF @Accion = 4
    BEGIN
        SELECT IdTipoUsuario, Descripcion, NombreVisible, Vigente
        FROM dbo.catcTiposUsuarios ORDER BY IdTipoUsuario;
        RETURN;
    END;

    -- 5. Consulta por IdTipoUsuario.
    IF @Accion = 5
    BEGIN
        SELECT IdTipoUsuario, Descripcion, NombreVisible, Vigente
        FROM dbo.catcTiposUsuarios WHERE IdTipoUsuario = @IdTipoUsuario;
        RETURN;
    END;

    -- 6. Reactivacion.
    IF @Accion = 6
    BEGIN
        UPDATE dbo.catcTiposUsuarios SET Vigente = 1 WHERE IdTipoUsuario = @IdTipoUsuario;
        SELECT @@ROWCOUNT AS FilasAfectadas;
        RETURN;
    END;

    -- 7. Consulta por clave tecnica.
    IF @Accion = 7
    BEGIN
        SELECT IdTipoUsuario, Descripcion, NombreVisible, Vigente
        FROM dbo.catcTiposUsuarios WHERE Descripcion = @Descripcion;
        RETURN;
    END;

    -- 8. Tipos de usuario vigentes, por nombre visible.
    IF @Accion = 8
    BEGIN
        SELECT IdTipoUsuario, Descripcion, NombreVisible, Vigente
        FROM dbo.catcTiposUsuarios WHERE Vigente = 1
        ORDER BY COALESCE(NULLIF(LTRIM(RTRIM(NombreVisible)), ''), Descripcion);
        RETURN;
    END;

    THROW 50001, 'Acción no válida para sp_catcTiposUsuarios.', 1;
END;
GO

INSERT INTO dbo.SialuSchemaChanges (Version) VALUES (N'role-display-name-2026-12-14-v1');
GO
