-- Retira cuatro columnas sin valores ni consumidores vigentes en SIALU.
-- No elimina filas. Abortara si aparecen datos o dependencias nuevas.
SET XACT_ABORT ON;

BEGIN TRY
    BEGIN TRANSACTION;

    IF OBJECT_ID(N'dbo.movdAmenazas', N'U') IS NULL
       OR OBJECT_ID(N'dbo.movdDisponibilidad', N'U') IS NULL
       OR OBJECT_ID(N'dbo.movdstgEventos', N'U') IS NULL
       OR COL_LENGTH(N'dbo.movdAmenazas', N'IndicadorCompromiso') IS NULL
       OR COL_LENGTH(N'dbo.movdDisponibilidad', N'Causa') IS NULL
       OR COL_LENGTH(N'dbo.movdstgEventos', N'NumeroLinea') IS NULL
       OR COL_LENGTH(N'dbo.movdstgEventos', N'MensajeError') IS NULL
        THROW 53801, 'Falta una tabla o columna esperada.', 1;

    IF EXISTS (SELECT 1 FROM dbo.movdAmenazas WITH (TABLOCKX, HOLDLOCK) WHERE IndicadorCompromiso IS NOT NULL)
       OR EXISTS (SELECT 1 FROM dbo.movdDisponibilidad WITH (TABLOCKX, HOLDLOCK) WHERE Causa IS NOT NULL)
       OR EXISTS (SELECT 1 FROM dbo.movdstgEventos WITH (TABLOCKX, HOLDLOCK) WHERE NumeroLinea IS NOT NULL OR MensajeError IS NOT NULL)
        THROW 53802, 'Una columna por retirar ya contiene datos.', 1;

    IF EXISTS (
        SELECT 1
        FROM sys.index_columns AS ic
        JOIN sys.columns AS c ON c.object_id = ic.object_id AND c.column_id = ic.column_id
        WHERE (ic.object_id = OBJECT_ID(N'dbo.movdAmenazas') AND c.name = N'IndicadorCompromiso')
           OR (ic.object_id = OBJECT_ID(N'dbo.movdDisponibilidad') AND c.name = N'Causa')
           OR (ic.object_id = OBJECT_ID(N'dbo.movdstgEventos') AND c.name IN (N'NumeroLinea', N'MensajeError'))
    ) OR EXISTS (
        SELECT 1
        FROM sys.sql_expression_dependencies AS d
        JOIN sys.columns AS c ON c.object_id = d.referenced_id AND c.column_id = d.referenced_minor_id
        WHERE (d.referenced_id = OBJECT_ID(N'dbo.movdAmenazas') AND c.name = N'IndicadorCompromiso')
           OR (d.referenced_id = OBJECT_ID(N'dbo.movdDisponibilidad') AND c.name = N'Causa')
           OR (d.referenced_id = OBJECT_ID(N'dbo.movdstgEventos') AND c.name IN (N'NumeroLinea', N'MensajeError'))
    )
        THROW 53803, 'Una columna por retirar tiene dependencias nuevas.', 1;

    ALTER TABLE dbo.movdAmenazas DROP COLUMN IndicadorCompromiso;
    ALTER TABLE dbo.movdDisponibilidad DROP COLUMN Causa;
    ALTER TABLE dbo.movdstgEventos DROP COLUMN NumeroLinea, MensajeError;

    COMMIT TRANSACTION;
END TRY
BEGIN CATCH
    IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;
    THROW;
END CATCH;
