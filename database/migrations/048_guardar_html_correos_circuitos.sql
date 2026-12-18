-- Guarda las dos versiones del aviso al crearlo para que reintentos y cambios de contactos no alteren su contenido.
IF COL_LENGTH('dbo.movdCorreoSaliente', 'CuerpoHtml') IS NULL
    ALTER TABLE dbo.movdCorreoSaliente ADD CuerpoHtml nvarchar(max) NULL;
