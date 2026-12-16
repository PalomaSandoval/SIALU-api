-- Alta de circuitos desde "Agregar circuito" (/catalogos/circuitos-bestel). Instalar con
-- scripts/install-orion-circuit-create-procedure.php (--check / --apply).
--
-- Inserta el circuito y su asociacion vigente con un NodeID de Orion en una sola transaccion: si cualquiera de las
-- dos inserciones o validaciones falla, no queda ninguna fila. Repite las reglas de sp_MantenerCircuito (022) y de
-- sp_AsignarNodoCircuitoOrion (025) con sus mismos numeros de THROW, para que la API los traduzca igual:
--   52311 datos obligatorios, 52312 proveedor inexistente o inactivo, 52313 CID repetido (vigente o no),
--   52340 IdFuente o NodeID no valido, 52342 NodeID asociado a otro circuito vigente.
-- @Switch es el nombre del nodo en Orion; la API lo consulta y comprueba que el nodo exista (dato externo a SIALU).
-- El nodo puede ser de cualquier area y grupo de Orion. Solo crea el procedimiento; no modifica filas al instalar.
CREATE OR ALTER PROCEDURE dbo.sp_AltaCircuitoOrion
    @IdProveedor int,
    @Switch nvarchar(150),
    @Enlace nvarchar(150),
    @CapacidadMbps smallint,
    @CID varchar(30),
    @IdFuente smallint,
    @NodeID int
AS
BEGIN
    SET NOCOUNT ON;
    SET XACT_ABORT ON;

    SET @Switch = NULLIF(LTRIM(RTRIM(@Switch)), N'');
    SET @Enlace = NULLIF(LTRIM(RTRIM(@Enlace)), N'');
    SET @CID = NULLIF(LTRIM(RTRIM(@CID)), '');
    IF @IdProveedor IS NULL OR @Switch IS NULL OR @Enlace IS NULL OR @CapacidadMbps IS NULL OR @CapacidadMbps <= 0 OR @CID IS NULL
        THROW 52311, 'Proveedor, switch, enlace, capacidad y CID son obligatorios.', 1;
    IF @IdFuente IS NULL OR @IdFuente <= 0 OR @NodeID IS NULL OR @NodeID <= 0
        THROW 52340, 'IdFuente o NodeID no valido.', 1;

    BEGIN TRANSACTION;
    IF NOT EXISTS (SELECT 1 FROM dbo.catdProveedoresServicio WITH (UPDLOCK, HOLDLOCK) WHERE IdProveedor = @IdProveedor AND Vigente = 1)
        THROW 52312, 'El proveedor no existe o esta inactivo.', 1;
    IF EXISTS (SELECT 1 FROM dbo.catdCircuitos WITH (UPDLOCK, HOLDLOCK) WHERE CID = @CID)
        THROW 52313, 'Ya existe otro circuito con ese CID.', 1;
    IF EXISTS (
        SELECT 1
        FROM dbo.catdCircuitoNodoOrion AS n WITH (UPDLOCK, HOLDLOCK)
        JOIN dbo.catdCircuitos AS c ON c.IdCircuito = n.IdCircuito
        WHERE n.IdFuente = @IdFuente AND n.NodeID = @NodeID AND n.Vigente = 1 AND c.Vigente = 1)
        THROW 52342, 'El NodeID ya pertenece a otro circuito vigente.', 1;

    INSERT INTO dbo.catdCircuitos (IdProveedor, [Switch], Enlace, CapacidadMbps, CID, Vigente)
    VALUES (@IdProveedor, @Switch, @Enlace, @CapacidadMbps, @CID, 1);
    DECLARE @IdCircuito int = SCOPE_IDENTITY();

    INSERT INTO dbo.catdCircuitoNodoOrion (IdCircuito, IdFuente, NodeID, Vigente)
    VALUES (@IdCircuito, @IdFuente, @NodeID, 1);
    DECLARE @IdCircuitoNodo int = SCOPE_IDENTITY();

    COMMIT TRANSACTION;
    SELECT 1 AS FilasAfectadas, @IdCircuito AS IdCircuito, @IdCircuitoNodo AS IdCircuitoNodo, @NodeID AS NodeID;
END;
GO
