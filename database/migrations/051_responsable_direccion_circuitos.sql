-- Campos opcionales del circuito y copia de los datos al detectar cada incidente.
IF COL_LENGTH('dbo.catdCircuitos', 'NombreResponsable') IS NULL
    ALTER TABLE dbo.catdCircuitos ADD NombreResponsable nvarchar(150) NULL;
IF COL_LENGTH('dbo.catdCircuitos', 'Direccion') IS NULL
    ALTER TABLE dbo.catdCircuitos ADD Direccion nvarchar(200) NULL;
IF COL_LENGTH('dbo.movdIncidenteCircuitoDetalle', 'NombreResponsable') IS NULL
    ALTER TABLE dbo.movdIncidenteCircuitoDetalle ADD NombreResponsable nvarchar(150) NULL;
IF COL_LENGTH('dbo.movdIncidenteCircuitoDetalle', 'Direccion') IS NULL
    ALTER TABLE dbo.movdIncidenteCircuitoDetalle ADD Direccion nvarchar(200) NULL;
GO
CREATE OR ALTER PROCEDURE dbo.sp_MantenerCircuito
    @Accion tinyint,
    @IdCircuito int,
    @IdProveedor int = NULL,
    @Switch nvarchar(150) = NULL,
    @Enlace nvarchar(150) = NULL,
    @CapacidadMbps smallint = NULL,
    @CID varchar(30) = NULL,
    @NombreResponsable nvarchar(150) = NULL,
    @Direccion nvarchar(200) = NULL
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
           CapacidadMbps = @CapacidadMbps, CID = @CID,
           NombreResponsable = NULLIF(LTRIM(RTRIM(@NombreResponsable)), N''),
           Direccion = NULLIF(LTRIM(RTRIM(@Direccion)), N'')
     WHERE IdCircuito = @IdCircuito AND Vigente = 1;
    SELECT @@ROWCOUNT AS FilasAfectadas;
END;
GO


CREATE OR ALTER PROCEDURE dbo.sp_ConsultarAdminCircuitosOrion
AS
BEGIN
    SET NOCOUNT ON;
    SELECT c.IdCircuito, c.IdProveedor, p.Nombre AS Proveedor, p.Vigente AS ProveedorVigente,
           c.CID, c.[Switch], c.Enlace, c.NombreResponsable, c.Direccion, c.CapacidadMbps, c.Vigente
    FROM dbo.catdCircuitos AS c
    JOIN dbo.catdProveedoresServicio AS p ON p.IdProveedor = c.IdProveedor
    ORDER BY c.Vigente DESC, c.CID, c.IdCircuito;
END;
GO


CREATE OR ALTER PROCEDURE dbo.sp_AltaCircuitoOrion
    @IdProveedor int,
    @Switch nvarchar(150),
    @Enlace nvarchar(150),
    @CapacidadMbps smallint,
    @CID varchar(30),
    @IdFuente smallint,
    @NodeID int,
    @NombreResponsable nvarchar(150) = NULL,
    @Direccion nvarchar(200) = NULL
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

    INSERT INTO dbo.catdCircuitos (IdProveedor, [Switch], Enlace, CapacidadMbps, CID, NombreResponsable, Direccion, Vigente)
    VALUES (@IdProveedor, @Switch, @Enlace, @CapacidadMbps, @CID,
            NULLIF(LTRIM(RTRIM(@NombreResponsable)), N''), NULLIF(LTRIM(RTRIM(@Direccion)), N''), 1);
    DECLARE @IdCircuito int = SCOPE_IDENTITY();

    INSERT INTO dbo.catdCircuitoNodoOrion (IdCircuito, IdFuente, NodeID, Vigente)
    VALUES (@IdCircuito, @IdFuente, @NodeID, 1);
    DECLARE @IdCircuitoNodo int = SCOPE_IDENTITY();

    COMMIT TRANSACTION;
    SELECT 1 AS FilasAfectadas, @IdCircuito AS IdCircuito, @IdCircuitoNodo AS IdCircuitoNodo, @NodeID AS NodeID;
END;
GO


