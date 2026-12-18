-- Las alertas de Orion se retiraron del producto. DOWN/UP permanece en movdEventos y movdDisponibilidad.
SET NOCOUNT ON;
IF @@TRANCOUNT = 0
    THROW 51950, 'La migración 050 requiere una transacción.', 1;
IF OBJECT_ID(N'dbo.movdAlertasOrion', N'U') IS NULL
    THROW 51951, 'Falta dbo.movdAlertasOrion.', 1;
IF EXISTS (SELECT 1 FROM sys.foreign_keys WHERE referenced_object_id = OBJECT_ID(N'dbo.movdAlertasOrion'))
    THROW 51952, 'Otra tabla depende de dbo.movdAlertasOrion.', 1;
DROP TABLE dbo.movdAlertasOrion;
DELETE FROM dbo.catdMapeoSeveridad WHERE ValorOrigen LIKE N'AlertSeverity:%'
    AND IdFuente = TRY_CONVERT(smallint, SESSION_CONTEXT(N'SialuOrionSourceId'));
