-- Lectura administrativa de circuitos Orion (pagina /catalogos/circuitos-bestel).
-- A diferencia de sp_ConsultarCircuitosOrion (vista de incidentes: solo vigentes y solo NodeID
-- solicitados), estos procedimientos devuelven tambien los registros inactivos. Son de solo lectura.
CREATE OR ALTER PROCEDURE dbo.sp_ConsultarAdminProveedoresServicio
AS
BEGIN
    SET NOCOUNT ON;
    SELECT p.IdProveedor, p.Nombre, p.Vigente
    FROM dbo.catdProveedoresServicio AS p
    ORDER BY p.Nombre, p.IdProveedor;
END;
GO

CREATE OR ALTER PROCEDURE dbo.sp_ConsultarAdminCircuitosOrion
AS
BEGIN
    SET NOCOUNT ON;
    SELECT c.IdCircuito, c.IdProveedor, p.Nombre AS Proveedor, p.Vigente AS ProveedorVigente,
           c.CID, c.[Switch], c.Enlace, c.CapacidadMbps, c.Vigente
    FROM dbo.catdCircuitos AS c
    JOIN dbo.catdProveedoresServicio AS p ON p.IdProveedor = c.IdProveedor
    ORDER BY c.Vigente DESC, c.CID, c.IdCircuito;
END;
GO

-- Asociaciones circuito-NodeID de la fuente indicada (la API envia el IdFuente configurado para Orion).
CREATE OR ALTER PROCEDURE dbo.sp_ConsultarAdminCircuitoNodosOrion
    @IdFuente smallint
AS
BEGIN
    SET NOCOUNT ON;
    IF @IdFuente IS NULL OR @IdFuente <= 0
        THROW 52400, 'IdFuente no valido.', 1;
    SELECT n.IdCircuitoNodo, n.IdCircuito, n.IdFuente, n.NodeID, n.Vigente
    FROM dbo.catdCircuitoNodoOrion AS n
    WHERE n.IdFuente = @IdFuente
    ORDER BY n.IdCircuito, n.Vigente DESC, n.NodeID, n.IdCircuitoNodo;
END;
GO

-- Cada telefono o correo es una fila; la agrupacion por NombreContacto y OrdenEscalamiento es de presentacion.
CREATE OR ALTER PROCEDURE dbo.sp_ConsultarAdminContactosProveedor
AS
BEGIN
    SET NOCOUNT ON;
    SELECT t.IdContacto, t.IdProveedor, p.Nombre AS Proveedor, t.NombreContacto,
           t.Tipo, t.Valor, t.OrdenEscalamiento, t.Vigente
    FROM dbo.catdContactosProveedor AS t
    JOIN dbo.catdProveedoresServicio AS p ON p.IdProveedor = t.IdProveedor
    ORDER BY p.Nombre, t.OrdenEscalamiento, LTRIM(RTRIM(t.NombreContacto)), t.Tipo DESC, t.IdContacto;
END;
