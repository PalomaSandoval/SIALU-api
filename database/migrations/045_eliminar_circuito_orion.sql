-- Eliminacion permanente de un circuito desde /catalogos/circuitos-bestel. Instalar con
-- scripts/install-orion-circuit-delete-procedure.php (--check / --apply).
--
-- Borra el circuito (activo o inactivo) y todas sus asociaciones con NodeID de Orion (de cualquier fuente, vigentes o
-- no) en una sola transaccion. Referencias revisadas el 2026-12-16:
--   * La unica clave foranea hacia dbo.catdCircuitos es FK_catdCircuitoNodoOrion_Circuito (NO ACTION), por eso las
--     asociaciones se borran primero. Ninguna tabla referencia dbo.catdCircuitoNodoOrion. No hay desencadenadores.
--   * El proveedor (dbo.catdProveedoresServicio) y sus contactos (dbo.catdContactosProveedor) no se tocan: el circuito
--     solo los referencia (FK_catdCircuitos_Proveedor) y los contactos pertenecen al proveedor, no al circuito.
--   * Los procedimientos que leen las tablas (sp_ConsultarCircuitosOrion, sp_ConsultarAdmin*) no guardan copias.
-- Devuelve FilasAfectadas (circuitos borrados: 1, o 0 si ya no existia) y NodosEliminados. Solo crea el procedimiento;
-- no modifica filas al instalar.
CREATE OR ALTER PROCEDURE dbo.sp_EliminarCircuitoOrion
    @IdCircuito int
AS
BEGIN
    SET NOCOUNT ON;
    SET XACT_ABORT ON;
    IF @IdCircuito IS NULL OR @IdCircuito <= 0
        THROW 52350, 'IdCircuito no valido.', 1;

    BEGIN TRANSACTION;
    IF NOT EXISTS (SELECT 1 FROM dbo.catdCircuitos WITH (UPDLOCK, HOLDLOCK) WHERE IdCircuito = @IdCircuito)
    BEGIN
        COMMIT TRANSACTION;
        SELECT 0 AS FilasAfectadas, 0 AS NodosEliminados;
        RETURN;
    END;

    DELETE FROM dbo.catdCircuitoNodoOrion WHERE IdCircuito = @IdCircuito;
    DECLARE @Nodos int = @@ROWCOUNT;
    DELETE FROM dbo.catdCircuitos WHERE IdCircuito = @IdCircuito;
    DECLARE @Circuitos int = @@ROWCOUNT;
    IF @Circuitos <> 1
        THROW 52351, 'No se pudo eliminar el circuito.', 1;

    COMMIT TRANSACTION;
    SELECT @Circuitos AS FilasAfectadas, @Nodos AS NodosEliminados;
END;
GO
