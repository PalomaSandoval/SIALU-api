-- Ejecutar mediante scripts/migrate-circuit-mail.php en una transaccion (--check / --apply).
--
-- Correos automaticos de caida y recuperacion de circuitos (sialu:circuit-mail:*).
-- Solo crea tablas nuevas: no modifica movdDisponibilidad, movdEventos ni los catalogos de circuitos, y no les
-- pone claves foraneas, para que la ingesta de Orion, las reconstrucciones de intervalos y 045 (eliminar circuito)
-- sigan funcionando igual. Los datos del circuito se copian al incidente cuando se detecta la caida.
--
--   movdIncidenteCircuito         un incidente por intervalo de movdDisponibilidad y proveedor (o un ensayo)
--   movdIncidenteCircuitoDetalle  circuitos del incidente (copia de CID, enlace, switch y capacidad)
--   movdCorreoSaliente            un aviso por incidente, tipo (CAIDA/RECUPERACION) y destinatario
--   movdCorreoSalienteIntento     cada intento de envio o conciliacion, con su resultado y error
--   movdCorreoEntrante            mensajes leidos del buzon por IMAP, con su asociacion al incidente
--   movdCorreoBuzon               avance de lectura por cuenta y carpeta (UIDVALIDITY + ultimo UID)
SET XACT_ABORT ON;

IF OBJECT_ID(N'dbo.SialuSchemaChanges', N'U') IS NULL
   OR OBJECT_ID(N'dbo.movdDisponibilidad', N'U') IS NULL
   OR OBJECT_ID(N'dbo.catdCircuitos', N'U') IS NULL
   OR OBJECT_ID(N'dbo.catdCircuitoNodoOrion', N'U') IS NULL
   OR OBJECT_ID(N'dbo.catdContactosProveedor', N'U') IS NULL
   OR OBJECT_ID(N'dbo.catdProveedoresServicio', N'U') IS NULL
    THROW 54701, 'El esquema no tiene el estado esperado.', 1;

IF EXISTS (SELECT 1 FROM dbo.SialuSchemaChanges WHERE Version = N'circuit-mail-2026-12-16-v1')
   OR OBJECT_ID(N'dbo.movdIncidenteCircuito', N'U') IS NOT NULL
   OR OBJECT_ID(N'dbo.movdCorreoSaliente', N'U') IS NOT NULL
   OR OBJECT_ID(N'dbo.movdCorreoEntrante', N'U') IS NOT NULL
    THROW 54702, 'La migracion ya esta aplicada.', 1;
GO

CREATE TABLE dbo.movdIncidenteCircuito (
    IdIncidente        bigint IDENTITY(1,1) NOT NULL CONSTRAINT PK_movdIncidenteCircuito PRIMARY KEY,
    IdFuente           smallint      NOT NULL,
    IdDisponibilidad   bigint        NULL,      -- NULL solo en ensayos
    IdEventoDown       bigint        NULL,
    IdEventoUp         bigint        NULL,
    NodeID             int           NOT NULL,
    IdProveedor        int           NOT NULL,
    Proveedor          nvarchar(100) NOT NULL,
    FechaDown          datetime2(3)  NOT NULL,  -- UTC
    FechaUp            datetime2(3)  NULL,      -- UTC
    EsEnsayo           bit           NOT NULL CONSTRAINT DF_movdIncidenteCircuito_EsEnsayo DEFAULT 0,
    FechaCreacion      datetime2(3)  NOT NULL CONSTRAINT DF_movdIncidenteCircuito_FechaCreacion DEFAULT SYSUTCDATETIME(),
    FechaRecuperacion  datetime2(3)  NULL,      -- cuando SIALU detecto el cierre del intervalo
    CONSTRAINT CK_movdIncidenteCircuito_Origen CHECK (EsEnsayo = 1 OR (IdDisponibilidad IS NOT NULL AND IdEventoDown IS NOT NULL)),
    CONSTRAINT CK_movdIncidenteCircuito_Fechas CHECK (FechaUp IS NULL OR FechaUp >= FechaDown)
);
-- Clave de deduplicacion: un incidente por intervalo y proveedor.
CREATE UNIQUE INDEX UX_movdIncidenteCircuito_Intervalo ON dbo.movdIncidenteCircuito (IdDisponibilidad, IdProveedor)
    WHERE IdDisponibilidad IS NOT NULL;
CREATE INDEX IX_movdIncidenteCircuito_Abiertos ON dbo.movdIncidenteCircuito (IdDisponibilidad)
    INCLUDE (IdProveedor) WHERE FechaUp IS NULL;
CREATE INDEX IX_movdIncidenteCircuito_Nodo ON dbo.movdIncidenteCircuito (NodeID, FechaDown);
GO

CREATE TABLE dbo.movdIncidenteCircuitoDetalle (
    IdIncidente    bigint        NOT NULL CONSTRAINT FK_movdIncidenteCircuitoDetalle_Incidente
                                 REFERENCES dbo.movdIncidenteCircuito (IdIncidente),
    IdCircuito     int           NOT NULL,
    CID            varchar(30)   NOT NULL,
    Enlace         nvarchar(150) NOT NULL,
    [Switch]       nvarchar(150) NOT NULL,
    CapacidadMbps  smallint      NULL,
    CONSTRAINT PK_movdIncidenteCircuitoDetalle PRIMARY KEY (IdIncidente, IdCircuito)
);
CREATE INDEX IX_movdIncidenteCircuitoDetalle_Circuito ON dbo.movdIncidenteCircuitoDetalle (IdCircuito, IdIncidente);
GO

CREATE TABLE dbo.movdCorreoSaliente (
    IdCorreoSaliente   bigint IDENTITY(1,1) NOT NULL CONSTRAINT PK_movdCorreoSaliente PRIMARY KEY,
    IdIncidente        bigint        NOT NULL CONSTRAINT FK_movdCorreoSaliente_Incidente
                                     REFERENCES dbo.movdIncidenteCircuito (IdIncidente),
    IdDisponibilidad   bigint        NULL,      -- copia del incidente, para la clave por intervalo y destinatario
    Tipo               varchar(12)   NOT NULL,
    IdCorreoCaida      bigint        NULL CONSTRAINT FK_movdCorreoSaliente_Caida
                                     REFERENCES dbo.movdCorreoSaliente (IdCorreoSaliente),
    IdContacto         int           NULL,
    Destinatario       nvarchar(320) NOT NULL,  -- cuenta interna configurada en CIRCUIT_MAIL_TO, en minusculas
    EnviadoA           nvarchar(320) NULL,      -- direccion real de envio
    MessageId          varchar(250)  NOT NULL,  -- sin < >; se fija al crear la fila y se conserva en los reintentos
    InReplyTo          varchar(250)  NULL,
    Asunto             nvarchar(300) NOT NULL,
    Cuerpo             nvarchar(max) NOT NULL,
    Estado             varchar(12)   NOT NULL CONSTRAINT DF_movdCorreoSaliente_Estado DEFAULT 'PENDIENTE',
    Intentos           tinyint       NOT NULL CONSTRAINT DF_movdCorreoSaliente_Intentos DEFAULT 0,
    ProximoIntento     datetime2(3)  NULL,
    UltimoError        nvarchar(1000) NULL,
    RespuestaServidor  nvarchar(500) NULL,
    GmailMsgId         varchar(20)   NULL,
    GmailThreadId      varchar(20)   NULL,
    FechaCreacion      datetime2(3)  NOT NULL CONSTRAINT DF_movdCorreoSaliente_FechaCreacion DEFAULT SYSUTCDATETIME(),
    FechaUltimoIntento datetime2(3)  NULL,
    FechaEnvio         datetime2(3)  NULL,
    CONSTRAINT CK_movdCorreoSaliente_Tipo CHECK (Tipo IN ('CAIDA', 'RECUPERACION')),
    CONSTRAINT CK_movdCorreoSaliente_Estado CHECK (Estado IN ('PENDIENTE', 'ENVIANDO', 'ENVIADO', 'REINTENTO', 'INCIERTO', 'FALLIDO', 'OMITIDO')),
    CONSTRAINT CK_movdCorreoSaliente_Relacion CHECK ((Tipo = 'CAIDA' AND IdCorreoCaida IS NULL) OR (Tipo = 'RECUPERACION' AND IdCorreoCaida IS NOT NULL)),
    CONSTRAINT CK_movdCorreoSaliente_Enviado CHECK (Estado <> 'ENVIADO' OR FechaEnvio IS NOT NULL)
);
-- Claves de deduplicacion: un aviso por tipo y destinatario en cada incidente y en cada intervalo.
CREATE UNIQUE INDEX UX_movdCorreoSaliente_Incidente ON dbo.movdCorreoSaliente (IdIncidente, Tipo, Destinatario);
CREATE UNIQUE INDEX UX_movdCorreoSaliente_Intervalo ON dbo.movdCorreoSaliente (IdDisponibilidad, Tipo, Destinatario)
    WHERE IdDisponibilidad IS NOT NULL;
CREATE UNIQUE INDEX UX_movdCorreoSaliente_MessageId ON dbo.movdCorreoSaliente (MessageId);
CREATE INDEX IX_movdCorreoSaliente_Pendientes ON dbo.movdCorreoSaliente (Estado, ProximoIntento)
    WHERE Estado IN ('PENDIENTE', 'REINTENTO', 'ENVIANDO', 'INCIERTO');
CREATE INDEX IX_movdCorreoSaliente_Hilo ON dbo.movdCorreoSaliente (GmailThreadId) WHERE GmailThreadId IS NOT NULL;
CREATE INDEX IX_movdCorreoSaliente_Caida ON dbo.movdCorreoSaliente (IdCorreoCaida) WHERE IdCorreoCaida IS NOT NULL;
GO

CREATE TABLE dbo.movdCorreoSalienteIntento (
    IdIntento          bigint IDENTITY(1,1) NOT NULL CONSTRAINT PK_movdCorreoSalienteIntento PRIMARY KEY,
    IdCorreoSaliente   bigint        NOT NULL CONSTRAINT FK_movdCorreoSalienteIntento_Correo
                                     REFERENCES dbo.movdCorreoSaliente (IdCorreoSaliente),
    Numero             tinyint       NOT NULL,
    FechaInicio        datetime2(3)  NOT NULL CONSTRAINT DF_movdCorreoSalienteIntento_FechaInicio DEFAULT SYSUTCDATETIME(),
    FechaFin           datetime2(3)  NULL,
    Resultado          varchar(12)   NOT NULL CONSTRAINT DF_movdCorreoSalienteIntento_Resultado DEFAULT 'EN_CURSO',
    Error              nvarchar(1000) NULL,
    RespuestaServidor  nvarchar(500) NULL,
    CONSTRAINT CK_movdCorreoSalienteIntento_Resultado CHECK (Resultado IN ('EN_CURSO', 'ENVIADO', 'ERROR', 'CONCILIADO', 'INCIERTO')),
    CONSTRAINT UX_movdCorreoSalienteIntento_Numero UNIQUE (IdCorreoSaliente, Numero)
);
GO

CREATE TABLE dbo.movdCorreoEntrante (
    IdCorreoEntrante   bigint IDENTITY(1,1) NOT NULL CONSTRAINT PK_movdCorreoEntrante PRIMARY KEY,
    Cuenta             nvarchar(320) NOT NULL,
    Carpeta            nvarchar(200) NOT NULL,
    UidValidity        bigint        NOT NULL,
    Uid                bigint        NOT NULL,
    GmailMsgId         varchar(20)   NULL,
    GmailThreadId      varchar(20)   NULL,
    MessageId          nvarchar(998) NULL,      -- sin < >
    MessageIdHash      char(64)      NULL,      -- SHA-256 hexadecimal de MessageId
    InReplyTo          nvarchar(998) NULL,
    Referencias        nvarchar(max) NULL,
    Remitente          nvarchar(320) NULL,
    RemitenteNombre    nvarchar(300) NULL,
    Para               nvarchar(max) NULL,      -- JSON [{"name":…,"address":…}]
    Cc                 nvarchar(max) NULL,
    ResponderA         nvarchar(max) NULL,
    Asunto             nvarchar(1000) NULL,
    FechaMensaje       datetime2(3)  NULL,      -- encabezado Date, en UTC
    FechaRecepcion     datetime2(3)  NOT NULL,  -- INTERNALDATE del servidor, en UTC
    FechaIngesta       datetime2(3)  NOT NULL CONSTRAINT DF_movdCorreoEntrante_FechaIngesta DEFAULT SYSUTCDATETIME(),
    Encabezados        nvarchar(max) NULL,
    CuerpoTexto        nvarchar(max) NULL,
    CuerpoHtml         nvarchar(max) NULL,
    Adjuntos           nvarchar(max) NULL,      -- JSON [{"filename":…,"type":…,"size":…}] (solo metadatos)
    FuenteCruda        varbinary(max) NULL,     -- mensaje RFC 5322 completo; NULL si excede el limite
    TamanoBytes        int           NOT NULL,
    Sha256             char(64)      NULL,
    Truncado           bit           NOT NULL CONSTRAINT DF_movdCorreoEntrante_Truncado DEFAULT 0,
    EsAutomatico       bit           NOT NULL CONSTRAINT DF_movdCorreoEntrante_EsAutomatico DEFAULT 0,
    IdIncidente        bigint        NULL CONSTRAINT FK_movdCorreoEntrante_Incidente
                                     REFERENCES dbo.movdIncidenteCircuito (IdIncidente),
    IdCorreoSaliente   bigint        NULL CONSTRAINT FK_movdCorreoEntrante_Saliente
                                     REFERENCES dbo.movdCorreoSaliente (IdCorreoSaliente),
    IdCircuito         int           NULL,
    MetodoAsociacion   varchar(20)   NULL,
    FechaAsociacion    datetime2(3)  NULL,
    CONSTRAINT CK_movdCorreoEntrante_Metodo CHECK (MetodoAsociacion IS NULL
        OR MetodoAsociacion IN ('IN_REPLY_TO', 'REFERENCIAS', 'HILO_GMAIL', 'TOKEN_ASUNTO')),
    CONSTRAINT CK_movdCorreoEntrante_Asociacion CHECK ((IdIncidente IS NULL AND MetodoAsociacion IS NULL)
        OR (IdIncidente IS NOT NULL AND MetodoAsociacion IS NOT NULL))
);
-- Clave de deduplicacion por posicion en el buzon; la de contenido (Sha256) cubre un cambio de UIDVALIDITY.
CREATE UNIQUE INDEX UX_movdCorreoEntrante_Uid ON dbo.movdCorreoEntrante (Cuenta, Carpeta, UidValidity, Uid);
CREATE INDEX IX_movdCorreoEntrante_Sha256 ON dbo.movdCorreoEntrante (Cuenta, Sha256) WHERE Sha256 IS NOT NULL;
CREATE INDEX IX_movdCorreoEntrante_MessageId ON dbo.movdCorreoEntrante (MessageIdHash) WHERE MessageIdHash IS NOT NULL;
CREATE INDEX IX_movdCorreoEntrante_Hilo ON dbo.movdCorreoEntrante (GmailThreadId) WHERE GmailThreadId IS NOT NULL;
CREATE INDEX IX_movdCorreoEntrante_Incidente ON dbo.movdCorreoEntrante (IdIncidente, FechaRecepcion) WHERE IdIncidente IS NOT NULL;
CREATE INDEX IX_movdCorreoEntrante_Fecha ON dbo.movdCorreoEntrante (FechaRecepcion);
GO

CREATE TABLE dbo.movdCorreoBuzon (
    Cuenta             nvarchar(320) NOT NULL,
    Carpeta            nvarchar(200) NOT NULL,
    UidValidity        bigint        NOT NULL,
    UltimoUid          bigint        NOT NULL,
    FechaUltimaLectura datetime2(3)  NULL,
    UltimoError        nvarchar(1000) NULL,
    FechaUltimoError   datetime2(3)  NULL,
    CONSTRAINT PK_movdCorreoBuzon PRIMARY KEY (Cuenta, Carpeta)
);
GO

INSERT INTO dbo.SialuSchemaChanges (Version, AppliedAt) VALUES (N'circuit-mail-2026-12-16-v1', SYSUTCDATETIME());
GO
