-- Asignacion del NodeID de Orion de un circuito desde "Editar circuito" (/catalogos/circuitos-bestel).
-- Deja al circuito con exactamente una asociacion vigente para la fuente indicada: desactiva las demas y
-- reactiva la asociacion previa con ese NodeID o crea una nueva. Las filas no se borran.
-- El filtro de area CERT / grupo WAN se valida en la API contra Orion (dato externo a SIALU).
CREATE OR ALTER PROCEDURE dbo.sp_AsignarNodoCircuitoOrion
    @IdCircuito int,
    @IdFuente smallint,
    @NodeID int
AS
BEGIN
    SET NOCOUNT ON;
    SET XACT_ABORT ON;
    IF @IdCircuito IS NULL OR @IdCircuito <= 0 OR @IdFuente IS NULL OR @IdFuente <= 0 OR @NodeID IS NULL OR @NodeID <= 0
        THROW 52340, 'IdCircuito, IdFuente o NodeID no valido.', 1;

    BEGIN TRANSACTION;
    IF NOT EXISTS (SELECT 1 FROM dbo.catdCircuitos WITH (UPDLOCK, HOLDLOCK) WHERE IdCircuito = @IdCircuito AND Vigente = 1)
        THROW 52341, 'El circuito no existe o esta inactivo.', 1;
    IF EXISTS (
        SELECT 1
        FROM dbo.catdCircuitoNodoOrion AS n WITH (UPDLOCK, HOLDLOCK)
        JOIN dbo.catdCircuitos AS c ON c.IdCircuito = n.IdCircuito
        WHERE n.IdFuente = @IdFuente AND n.NodeID = @NodeID AND n.Vigente = 1
          AND c.Vigente = 1 AND n.IdCircuito <> @IdCircuito)
        THROW 52342, 'El NodeID ya pertenece a otro circuito vigente.', 1;

    DECLARE @Conservar int = (
        SELECT TOP (1) IdCircuitoNodo
        FROM dbo.catdCircuitoNodoOrion WITH (UPDLOCK, HOLDLOCK)
        WHERE IdCircuito = @IdCircuito AND IdFuente = @IdFuente AND NodeID = @NodeID
        ORDER BY Vigente DESC, IdCircuitoNodo DESC);

    UPDATE dbo.catdCircuitoNodoOrion
       SET Vigente = 0
     WHERE IdCircuito = @IdCircuito AND IdFuente = @IdFuente AND Vigente = 1
       AND IdCircuitoNodo <> ISNULL(@Conservar, 0);

    IF @Conservar IS NULL
    BEGIN
        INSERT INTO dbo.catdCircuitoNodoOrion (IdCircuito, IdFuente, NodeID, Vigente)
        VALUES (@IdCircuito, @IdFuente, @NodeID, 1);
        SET @Conservar = SCOPE_IDENTITY();
    END
    ELSE
        UPDATE dbo.catdCircuitoNodoOrion SET Vigente = 1 WHERE IdCircuitoNodo = @Conservar AND Vigente = 0;

    COMMIT TRANSACTION;
    SELECT @Conservar AS IdCircuitoNodo, @NodeID AS NodeID;
END;
GO
