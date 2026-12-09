-- Circuitos y contactos vigentes de los nodos Orion solicitados.
-- @NodeIDs es un arreglo JSON de NodeID; el estado CAIDO se valida antes en la API
-- con la instantánea reciente de Orion, no se infiere de estas tablas de catálogo.
CREATE OR ALTER PROCEDURE dbo.sp_ConsultarCircuitosOrion
    @IdFuente smallint,
    @NodeIDs nvarchar(max)
AS
BEGIN
    SET NOCOUNT ON;

    IF @IdFuente IS NULL OR @NodeIDs IS NULL OR ISJSON(@NodeIDs) <> 1
        THROW 52200, 'IdFuente o lista JSON de NodeID no válida.', 1;

    ;WITH Nodos AS (
        SELECT DISTINCT TRY_CONVERT(int, [value]) AS NodeID
        FROM OPENJSON(@NodeIDs)
        WHERE TRY_CONVERT(int, [value]) > 0
    )
    SELECT DISTINCT n.NodeID AS NodoOrigen,
           c.IdCircuito, p.Nombre AS Proveedor, c.CID,
           c.[Switch], c.Enlace, c.CapacidadMbps,
           t.IdContacto, t.NombreContacto, t.Tipo, t.Valor, t.OrdenEscalamiento
    FROM Nodos AS solicitados
    JOIN dbo.catdCircuitoNodoOrion AS n
      ON n.NodeID = solicitados.NodeID AND n.IdFuente = @IdFuente AND n.Vigente = 1
    JOIN dbo.catdCircuitos AS c
      ON c.IdCircuito = n.IdCircuito AND c.Vigente = 1
    JOIN dbo.catdProveedoresServicio AS p
      ON p.IdProveedor = c.IdProveedor AND p.Vigente = 1
    LEFT JOIN dbo.catdContactosProveedor AS t
      ON t.IdProveedor = p.IdProveedor AND t.Vigente = 1
    ORDER BY n.NodeID, c.CID, t.OrdenEscalamiento, t.IdContacto;
END;
GO

-- Accion 2: baja logica individual de circuito, relacion de nodo o contacto.
-- Accion 3: actualizacion completa de campos editables. El proveedor solo admite actualizacion.
-- Las cuatro tablas conservan sus claves e historial; ninguna accion elimina filas.
CREATE OR ALTER PROCEDURE dbo.sp_MantenerProveedorServicio
    @Accion tinyint,
    @IdProveedor int,
    @Nombre nvarchar(100) = NULL,
    @Procedimiento nvarchar(max) = NULL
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
    UPDATE dbo.catdProveedoresServicio
       SET Nombre = @Nombre, Procedimiento = @Procedimiento
     WHERE IdProveedor = @IdProveedor AND Vigente = 1;
    SELECT @@ROWCOUNT AS FilasAfectadas;
END;
GO

CREATE OR ALTER PROCEDURE dbo.sp_MantenerCircuito
    @Accion tinyint,
    @IdCircuito int,
    @IdProveedor int = NULL,
    @Switch nvarchar(150) = NULL,
    @Enlace nvarchar(150) = NULL,
    @CapacidadMbps smallint = NULL,
    @CID varchar(30) = NULL
AS
BEGIN
    SET NOCOUNT ON;
    SET XACT_ABORT ON;
    IF @Accion IS NULL OR @Accion NOT IN (2, 3) OR @IdCircuito IS NULL OR @IdCircuito <= 0
        THROW 52310, 'Accion o IdCircuito no valido.', 1;

    IF @Accion = 2
    BEGIN
        UPDATE dbo.catdCircuitos SET Vigente = 0 WHERE IdCircuito = @IdCircuito AND Vigente = 1;
        SELECT @@ROWCOUNT AS FilasAfectadas;
        RETURN;
    END;

    SET @Switch = NULLIF(LTRIM(RTRIM(@Switch)), N'');
    SET @Enlace = NULLIF(LTRIM(RTRIM(@Enlace)), N'');
    SET @CID = NULLIF(LTRIM(RTRIM(@CID)), '');
    IF @IdProveedor IS NULL OR @Switch IS NULL OR @Enlace IS NULL OR @CapacidadMbps IS NULL OR @CapacidadMbps <= 0 OR @CID IS NULL
        THROW 52311, 'Proveedor, switch, enlace, capacidad y CID son obligatorios.', 1;
    IF NOT EXISTS (SELECT 1 FROM dbo.catdProveedoresServicio WHERE IdProveedor = @IdProveedor AND Vigente = 1)
        THROW 52312, 'El proveedor no existe o esta inactivo.', 1;
    IF EXISTS (SELECT 1 FROM dbo.catdCircuitos WHERE CID = @CID AND IdCircuito <> @IdCircuito)
        THROW 52313, 'Ya existe otro circuito con ese CID.', 1;
    UPDATE dbo.catdCircuitos
       SET IdProveedor = @IdProveedor, [Switch] = @Switch, Enlace = @Enlace,
           CapacidadMbps = @CapacidadMbps, CID = @CID
     WHERE IdCircuito = @IdCircuito AND Vigente = 1;
    SELECT @@ROWCOUNT AS FilasAfectadas;
END;
GO

CREATE OR ALTER PROCEDURE dbo.sp_MantenerContactoProveedor
    @Accion tinyint,
    @IdContacto int,
    @IdProveedor int = NULL,
    @NombreContacto nvarchar(150) = NULL,
    @Tipo varchar(20) = NULL,
    @Valor nvarchar(320) = NULL,
    @OrdenEscalamiento tinyint = NULL
AS
BEGIN
    SET NOCOUNT ON;
    SET XACT_ABORT ON;
    IF @Accion IS NULL OR @Accion NOT IN (2, 3) OR @IdContacto IS NULL OR @IdContacto <= 0
        THROW 52330, 'Accion o IdContacto no valido.', 1;

    IF @Accion = 2
    BEGIN
        UPDATE dbo.catdContactosProveedor SET Vigente = 0 WHERE IdContacto = @IdContacto AND Vigente = 1;
        SELECT @@ROWCOUNT AS FilasAfectadas;
        RETURN;
    END;

    SET @NombreContacto = NULLIF(LTRIM(RTRIM(@NombreContacto)), N'');
    SET @Valor = NULLIF(LTRIM(RTRIM(@Valor)), N'');
    IF @IdProveedor IS NULL OR @Tipo IS NULL OR @Tipo NOT IN ('TELEFONO', 'CORREO')
       OR @Valor IS NULL OR @OrdenEscalamiento IS NULL OR @OrdenEscalamiento < 1
        THROW 52331, 'Proveedor, tipo, valor y orden de escalamiento validos son obligatorios.', 1;
    IF NOT EXISTS (SELECT 1 FROM dbo.catdProveedoresServicio WHERE IdProveedor = @IdProveedor AND Vigente = 1)
        THROW 52332, 'El proveedor no existe o esta inactivo.', 1;
    UPDATE dbo.catdContactosProveedor
       SET IdProveedor = @IdProveedor, NombreContacto = @NombreContacto, Tipo = @Tipo,
           Valor = @Valor, OrdenEscalamiento = @OrdenEscalamiento
     WHERE IdContacto = @IdContacto AND Vigente = 1;
    SELECT @@ROWCOUNT AS FilasAfectadas;
END;

