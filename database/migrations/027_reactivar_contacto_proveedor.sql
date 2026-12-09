-- Reactivación de contactos completos: agrega Accion 4 a
-- dbo.sp_MantenerContactoProveedor, conservando el alta y el orden opcional de 026.
--   Accion 1: alta de un medio (@IdContacto NULL). Devuelve FilasAfectadas e IdContacto.
--   Accion 2: baja logica individual (sin cambios respecto a 022).
--   Accion 3: actualizacion de un medio vigente.
--   Accion 4: reactivacion individual de un medio inactivo; la API aplica la accion a todo el contacto.
-- Sin @OrdenEscalamiento, el orden se toma del contacto vigente del mismo proveedor con el mismo nombre; si no hay,
-- la actualizacion conserva el orden actual y el alta usa el siguiente del proveedor (tope 255). Las filas existentes
-- no se modifican al instalar. CREATE OR ALTER conserva los permisos EXECUTE ya otorgados.
CREATE OR ALTER PROCEDURE dbo.sp_MantenerContactoProveedor
    @Accion tinyint,
    @IdContacto int = NULL,
    @IdProveedor int = NULL,
    @NombreContacto nvarchar(150) = NULL,
    @Tipo varchar(20) = NULL,
    @Valor nvarchar(320) = NULL,
    @OrdenEscalamiento tinyint = NULL
AS
BEGIN
    SET NOCOUNT ON;
    SET XACT_ABORT ON;
    IF @Accion IS NULL OR @Accion NOT IN (1, 2, 3, 4)
       OR (@Accion = 1 AND @IdContacto IS NOT NULL)
       OR (@Accion IN (2, 3, 4) AND (@IdContacto IS NULL OR @IdContacto <= 0))
        THROW 52330, 'Accion o IdContacto no valido.', 1;

    IF @Accion = 2
    BEGIN
        UPDATE dbo.catdContactosProveedor SET Vigente = 0 WHERE IdContacto = @IdContacto AND Vigente = 1;
        SELECT @@ROWCOUNT AS FilasAfectadas;
        RETURN;
    END;

    IF @Accion = 4
    BEGIN
        UPDATE dbo.catdContactosProveedor SET Vigente = 1 WHERE IdContacto = @IdContacto AND Vigente = 0;
        SELECT @@ROWCOUNT AS FilasAfectadas;
        RETURN;
    END;

    SET @NombreContacto = NULLIF(LTRIM(RTRIM(@NombreContacto)), N'');
    SET @Valor = NULLIF(LTRIM(RTRIM(@Valor)), N'');
    IF @IdProveedor IS NULL OR @Tipo IS NULL OR @Tipo NOT IN ('TELEFONO', 'CORREO')
       OR @Valor IS NULL OR @OrdenEscalamiento = 0
        THROW 52331, 'Proveedor, tipo y valor validos son obligatorios.', 1;

    BEGIN TRANSACTION;
    IF NOT EXISTS (SELECT 1 FROM dbo.catdProveedoresServicio WHERE IdProveedor = @IdProveedor AND Vigente = 1)
        THROW 52332, 'El proveedor no existe o esta inactivo.', 1;

    IF @OrdenEscalamiento IS NULL
        SET @OrdenEscalamiento = (
            SELECT TOP (1) OrdenEscalamiento
            FROM dbo.catdContactosProveedor WITH (UPDLOCK, HOLDLOCK)
            WHERE IdProveedor = @IdProveedor AND Vigente = 1 AND IdContacto <> ISNULL(@IdContacto, 0)
              AND ISNULL(LTRIM(RTRIM(NombreContacto)), N'') = ISNULL(@NombreContacto, N'')
            ORDER BY OrdenEscalamiento, IdContacto);

    IF @Accion = 3
    BEGIN
        UPDATE dbo.catdContactosProveedor
           SET IdProveedor = @IdProveedor, NombreContacto = @NombreContacto, Tipo = @Tipo,
               Valor = @Valor, OrdenEscalamiento = ISNULL(@OrdenEscalamiento, OrdenEscalamiento)
         WHERE IdContacto = @IdContacto AND Vigente = 1;
        DECLARE @Filas int = @@ROWCOUNT;
        COMMIT TRANSACTION;
        SELECT @Filas AS FilasAfectadas;
        RETURN;
    END;

    IF @OrdenEscalamiento IS NULL
        SELECT @OrdenEscalamiento = CASE WHEN ISNULL(MAX(OrdenEscalamiento), 0) >= 255 THEN 255 ELSE ISNULL(MAX(OrdenEscalamiento), 0) + 1 END
        FROM dbo.catdContactosProveedor WITH (UPDLOCK, HOLDLOCK)
        WHERE IdProveedor = @IdProveedor AND Vigente = 1;

    INSERT INTO dbo.catdContactosProveedor (IdProveedor, NombreContacto, Tipo, Valor, OrdenEscalamiento, Vigente)
    VALUES (@IdProveedor, @NombreContacto, @Tipo, @Valor, @OrdenEscalamiento, 1);
    DECLARE @Nuevo int = SCOPE_IDENTITY();
    COMMIT TRANSACTION;
    SELECT 1 AS FilasAfectadas, @Nuevo AS IdContacto;
END;
GO
