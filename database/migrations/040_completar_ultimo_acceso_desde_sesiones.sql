-- Recupera el ultimo acceso conocido de las sesiones ya registradas.
-- Los accesos nuevos se actualizan desde UsuarioRepository.
SET XACT_ABORT ON;

BEGIN TRY
    BEGIN TRANSACTION;

    IF OBJECT_ID(N'dbo.catcUsuarios', N'U') IS NULL
       OR OBJECT_ID(N'dbo.movcSesiones', N'U') IS NULL
       OR COL_LENGTH(N'dbo.catcUsuarios', N'UltimoAcceso') IS NULL
       OR COL_LENGTH(N'dbo.catcUsuarios', N'UltimaIP') IS NULL
       OR COL_LENGTH(N'dbo.catcUsuarios', N'UltimoHost') IS NULL
        THROW 54001, 'Falta una tabla o columna de acceso esperada.', 1;

    ;WITH ultima AS (
        SELECT IdUsuario, IP, HOST, Fecha_Inicio,
               ROW_NUMBER() OVER (PARTITION BY IdUsuario ORDER BY Fecha_Inicio DESC, IdSesion DESC) AS orden
        FROM dbo.movcSesiones
        WHERE Fecha_Inicio IS NOT NULL AND IP IS NOT NULL
    )
    UPDATE u
       SET UltimoAcceso = s.Fecha_Inicio,
           UltimaIP = s.IP,
           UltimoHost = CASE WHEN s.HOST = s.IP OR s.HOST = 'DESCONOCIDO' THEN NULL ELSE s.HOST END
    FROM dbo.catcUsuarios AS u
    JOIN ultima AS s ON s.IdUsuario = u.IdUsuario AND s.orden = 1
    WHERE u.UltimoAcceso IS NULL AND u.UltimaIP IS NULL AND u.UltimoHost IS NULL;

    COMMIT TRANSACTION;
END TRY
BEGIN CATCH
    IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;
    THROW;
END CATCH;
