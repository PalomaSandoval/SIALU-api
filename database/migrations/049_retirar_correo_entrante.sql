-- Se conservan los avisos salientes y la conciliación IMAP de la carpeta Enviados.
-- Los registros entrantes deben haberse eliminado antes de retirar estas tablas.
IF OBJECT_ID(N'dbo.movdCorreoEntrante', N'U') IS NOT NULL
BEGIN
    IF EXISTS (SELECT 1 FROM dbo.movdCorreoEntrante)
        THROW 54901, 'movdCorreoEntrante no esta vacia; no se eliminara.', 1;
    DROP TABLE dbo.movdCorreoEntrante;
END;

IF OBJECT_ID(N'dbo.movdCorreoBuzon', N'U') IS NOT NULL
    DROP TABLE dbo.movdCorreoBuzon;
