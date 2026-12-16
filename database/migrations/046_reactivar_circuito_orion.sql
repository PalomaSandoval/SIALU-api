-- Reactiva un circuito conservando sus asociaciones de nodo. Comprueba que el proveedor siga vigente
-- y que sus NodeID vigentes para la fuente no pertenezcan ya a otro circuito activo.
CREATE OR ALTER PROCEDURE dbo.sp_ReactivarCircuitoOrion
    @IdCircuito int,
    @IdFuente smallint
AS
BEGIN
    SET NOCOUNT ON;
    SET XACT_ABORT ON;
    IF @IdCircuito IS NULL OR @IdCircuito <= 0 OR @IdFuente IS NULL OR @IdFuente <= 0
        THROW 52340, 'IdCircuito o IdFuente no valido.', 1;

    BEGIN TRANSACTION;
    DECLARE @IdProveedor int;
    SELECT @IdProveedor = IdProveedor
    FROM dbo.catdCircuitos WITH (UPDLOCK, HOLDLOCK)
    WHERE IdCircuito = @IdCircuito AND Vigente = 0;

    IF @IdProveedor IS NULL
    BEGIN
        COMMIT TRANSACTION;
        SELECT 0 AS FilasAfectadas;
        RETURN;
    END;
    IF NOT EXISTS (SELECT 1 FROM dbo.catdProveedoresServicio WITH (UPDLOCK, HOLDLOCK)
                   WHERE IdProveedor = @IdProveedor AND Vigente = 1)
        THROW 52312, 'El proveedor no existe o esta inactivo.', 1;
    IF NOT EXISTS (SELECT 1 FROM dbo.catdCircuitoNodoOrion WITH (UPDLOCK, HOLDLOCK)
                   WHERE IdCircuito = @IdCircuito AND IdFuente = @IdFuente AND Vigente = 1)
        THROW 52343, 'El circuito no tiene un nodo vigente para Orion.', 1;
    IF EXISTS (
        SELECT 1 FROM dbo.catdCircuitoNodoOrion AS propio WITH (UPDLOCK, HOLDLOCK)
        JOIN dbo.catdCircuitoNodoOrion AS ajeno WITH (UPDLOCK, HOLDLOCK)
          ON ajeno.IdFuente = propio.IdFuente AND ajeno.NodeID = propio.NodeID
         AND ajeno.IdCircuito <> propio.IdCircuito AND ajeno.Vigente = 1
        JOIN dbo.catdCircuitos AS c ON c.IdCircuito = ajeno.IdCircuito AND c.Vigente = 1
        WHERE propio.IdCircuito = @IdCircuito AND propio.IdFuente = @IdFuente AND propio.Vigente = 1)
        THROW 52342, 'El NodeID ya pertenece a otro circuito vigente.', 1;

    UPDATE dbo.catdCircuitos SET Vigente = 1 WHERE IdCircuito = @IdCircuito AND Vigente = 0;
    DECLARE @Filas int = @@ROWCOUNT;
    COMMIT TRANSACTION;
    SELECT @Filas AS FilasAfectadas;
END;
GO
