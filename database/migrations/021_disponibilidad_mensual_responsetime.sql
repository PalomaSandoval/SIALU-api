-- Reporte mensual de disponibilidad, versión 2 (disp-mensual-v2): los porcentajes se calculan con SWQL sobre
-- Orion.ResponseTime, ponderando cada registro por Weight (segundos que representa):
--     disponibilidad = SUM(Availability * Weight) / SUM(Weight)
-- Cada cálculo corresponde a UN mes. Los límites del mes se fijan en la hora local de Orion y se convierten a UTC
-- con TOUTC de Orion para filtrar ObservationTimestamp. Un mes cerrado usa el mes calendario completo; el mes en
-- curso es provisional hasta el reloj de Orion al consultar (UtcCorte).
-- Se guardan las sumas exactas (Availability*Weight y Weight) por nodo y día local: el porcentaje del mes, de cada
-- día y de cada grupo/área/total se recalcula de ellas sin redondeos intermedios; solo se redondea al presentar.
-- Un cálculo terminado (COMPLETA o FALLIDA) no se modifica. No toca las tablas de la versión 1 (migración 020):
-- las capturas de «Availability Statistics» existentes se conservan tal como están.
-- Se ejecuta una vez desde scripts/migrate-monthly-availability-v2.php dentro de una única transacción.
SET NOCOUNT ON;
IF @@TRANCOUNT = 0
    THROW 52100, 'La migración 021 debe ejecutarse dentro de la transacción de migrate-monthly-availability-v2.php.', 1;
IF OBJECT_ID(N'dbo.movdDispCalculo', N'U') IS NOT NULL
    THROW 52101, 'Las tablas de disponibilidad mensual v2 ya existen; revisar antes de migrar.', 1;
GO
CREATE TABLE [dbo].[movdDispCalculo](
    [IdCalculo] bigint IDENTITY(1,1) NOT NULL,
    [Uuid] uniqueidentifier NOT NULL,
    -- Mes local de Orion (YYYY-MM) que cubre el cálculo.
    [Mes] char(7) NOT NULL,
    -- PROGRAMADA (programador) o MANUAL (administrador o consola).
    [Origen] varchar(10) NOT NULL,
    [IdUsuarioSolicita] int NULL,
    [FechaSolicitud] datetime2(3) NOT NULL,
    [Estado] varchar(10) NOT NULL,
    [FechaInicio] datetime2(3) NULL,
    [FechaFin] datetime2(3) NULL,
    [Latido] datetime2(3) NULL,
    -- 1 cuando el corte es anterior al fin del mes (mes en curso al consultar).
    [Provisional] bit NULL,
    -- Límites del mes en hora local de Orion, [LocalInicio, LocalFin), y su conversión a UTC hecha por Orion (TOUTC).
    [LocalInicio] datetime2(0) NULL,
    [LocalFin] datetime2(0) NULL,
    [UtcInicio] datetime2(3) NULL,
    [UtcFin] datetime2(3) NULL,
    -- Fin efectivo del filtro ObservationTimestamp < UtcCorte: UtcFin en un mes cerrado; el reloj de Orion en el provisional.
    [UtcCorte] datetime2(3) NULL,
    [LocalCorte] datetime2(3) NULL,
    -- Reloj de Orion (GETUTCDATE/GETDATE de SWIS) al consultar.
    [RelojOrionUtc] datetime2(3) NULL,
    [RelojOrionLocal] datetime2(3) NULL,
    [TotalNodos] int NULL,
    [NodosConDatos] int NULL,
    [NodosSinDatos] int NULL,
    -- Filas de Orion.ResponseTime incluidas (de nodos del inventario).
    [Registros] bigint NULL,
    [Advertencias] nvarchar(max) NULL,
    [VersionCalculo] varchar(30) NOT NULL,
    -- SHA-256 del contenido canónico (periodo, nodos, días y resúmenes) al cerrar el cálculo.
    [HashContenido] char(64) NULL,
    [MensajeError] nvarchar(500) NULL,
    CONSTRAINT [PK_movdDispCalculo] PRIMARY KEY CLUSTERED ([IdCalculo]),
    CONSTRAINT [UX_movdDispCalculo_Uuid] UNIQUE ([Uuid]),
    CONSTRAINT [CK_movdDispCalculo_Mes] CHECK ([Mes] LIKE '[12][0-9][0-9][0-9]-[01][0-9]'),
    CONSTRAINT [CK_movdDispCalculo_Origen] CHECK ([Origen] IN ('PROGRAMADA', 'MANUAL')),
    CONSTRAINT [CK_movdDispCalculo_Estado] CHECK ([Estado] IN ('PENDIENTE', 'EN_PROCESO', 'COMPLETA', 'FALLIDA')),
    CONSTRAINT [CK_movdDispCalculo_Completa] CHECK ([Estado] <> 'COMPLETA' OR ([HashContenido] IS NOT NULL AND [Provisional] IS NOT NULL
        AND [UtcInicio] IS NOT NULL AND [UtcFin] IS NOT NULL AND [UtcCorte] IS NOT NULL AND [UtcCorte] > [UtcInicio] AND [UtcCorte] <= [UtcFin]
        AND ([Provisional] = 1 OR [UtcCorte] = [UtcFin])))
);
CREATE INDEX [IX_movdDispCalculo_Mes] ON [dbo].[movdDispCalculo]([Mes], [Estado], [IdCalculo] DESC);
CREATE INDEX [IX_movdDispCalculo_Estado] ON [dbo].[movdDispCalculo]([Estado], [IdCalculo]);

-- Un nodo de Orion.Nodes al consultar. Sin registros en el periodo: Registros = 0 y sumas NULL («sin datos»).
CREATE TABLE [dbo].[movdDispCalculoNodo](
    [IdCalculo] bigint NOT NULL,
    [NodoOrigen] int NOT NULL,
    [Nombre] nvarchar(255) NULL,
    [Departamento] nvarchar(255) NULL,
    [Ciudad] nvarchar(255) NULL,
    [Area] nvarchar(255) NULL,
    [Grupo] nvarchar(255) NULL,
    [Registros] int NOT NULL,
    -- SUM(Availability * Weight) y SUM(Weight) del mes: suma exacta de las de sus días.
    [SumaPonderada] decimal(28,10) NULL,
    [Segundos] decimal(20,4) NULL,
    -- Presentación: SumaPonderada / Segundos redondeado a tres decimales.
    [Disponibilidad] decimal(6,3) NULL,
    CONSTRAINT [PK_movdDispCalculoNodo] PRIMARY KEY CLUSTERED ([IdCalculo], [NodoOrigen]),
    CONSTRAINT [FK_movdDispCalculoNodo_Calculo] FOREIGN KEY ([IdCalculo]) REFERENCES [dbo].[movdDispCalculo]([IdCalculo]),
    CONSTRAINT [CK_movdDispCalculoNodo_Nodo] CHECK ([NodoOrigen] > 0),
    CONSTRAINT [CK_movdDispCalculoNodo_Datos] CHECK (([Registros] = 0 AND [SumaPonderada] IS NULL AND [Segundos] IS NULL AND [Disponibilidad] IS NULL)
        OR ([Registros] > 0 AND [SumaPonderada] >= 0 AND [Segundos] > 0 AND [Disponibilidad] BETWEEN 0 AND 100))
);

-- Un día local de Orion con registros de un nodo. Sin fila = sin registros ese día («s/d»), nunca 0 %.
CREATE TABLE [dbo].[movdDispCalculoDia](
    [IdCalculo] bigint NOT NULL,
    [NodoOrigen] int NOT NULL,
    [Dia] tinyint NOT NULL,
    [Registros] int NOT NULL,
    [SumaPonderada] decimal(28,10) NOT NULL,
    [Segundos] decimal(20,4) NOT NULL,
    -- Presentación: 100 - SumaPonderada / Segundos redondeado a tres decimales.
    [Caida] decimal(6,3) NOT NULL,
    CONSTRAINT [PK_movdDispCalculoDia] PRIMARY KEY CLUSTERED ([IdCalculo], [NodoOrigen], [Dia]),
    CONSTRAINT [FK_movdDispCalculoDia_Nodo] FOREIGN KEY ([IdCalculo], [NodoOrigen]) REFERENCES [dbo].[movdDispCalculoNodo]([IdCalculo], [NodoOrigen]),
    CONSTRAINT [CK_movdDispCalculoDia_Dia] CHECK ([Dia] BETWEEN 1 AND 31),
    CONSTRAINT [CK_movdDispCalculoDia_Datos] CHECK ([Registros] > 0 AND [SumaPonderada] >= 0 AND [Segundos] > 0 AND [Caida] BETWEEN 0 AND 100)
);

-- Resúmenes general, de área y de grupo: mismas sumas ponderadas de todos los registros de sus nodos.
CREATE TABLE [dbo].[movdDispCalculoResumen](
    [IdCalculo] bigint NOT NULL,
    [Orden] int NOT NULL,
    [Nivel] varchar(10) NOT NULL,
    [Area] nvarchar(255) NULL,
    [Grupo] nvarchar(255) NULL,
    [TotalNodos] int NOT NULL,
    [NodosConDatos] int NOT NULL,
    [SumaPonderada] decimal(28,10) NULL,
    [Segundos] decimal(20,4) NULL,
    [Disponibilidad] decimal(6,3) NULL,
    -- JSON {"1": "0.000", "2": null, ...}: porcentaje de caída del día (tres decimales); null = s/d.
    [CaidaPorDia] nvarchar(max) NOT NULL,
    CONSTRAINT [PK_movdDispCalculoResumen] PRIMARY KEY CLUSTERED ([IdCalculo], [Orden]),
    CONSTRAINT [FK_movdDispCalculoResumen_Calculo] FOREIGN KEY ([IdCalculo]) REFERENCES [dbo].[movdDispCalculo]([IdCalculo]),
    CONSTRAINT [CK_movdDispCalculoResumen_Nivel] CHECK ([Nivel] IN ('GENERAL', 'AREA', 'GRUPO')),
    CONSTRAINT [CK_movdDispCalculoResumen_Conteos] CHECK ([NodosConDatos] BETWEEN 0 AND [TotalNodos]),
    CONSTRAINT [CK_movdDispCalculoResumen_Disp] CHECK (([NodosConDatos] = 0 AND [Disponibilidad] IS NULL AND [Segundos] IS NULL)
        OR ([NodosConDatos] > 0 AND [Disponibilidad] BETWEEN 0 AND 100 AND [Segundos] > 0))
);
GO
-- Un cálculo terminado no cambia ni se borra.
CREATE TRIGGER [dbo].[TR_movdDispCalculo_Inmutable] ON [dbo].[movdDispCalculo] AFTER UPDATE, DELETE AS
BEGIN
    SET NOCOUNT ON;
    IF EXISTS (SELECT 1 FROM deleted WHERE [Estado] IN ('COMPLETA', 'FALLIDA'))
        THROW 52110, 'Un cálculo de disponibilidad terminado no se puede modificar ni borrar.', 1;
END
GO
CREATE TRIGGER [dbo].[TR_movdDispCalculoNodo_Inmutable] ON [dbo].[movdDispCalculoNodo] AFTER INSERT, UPDATE, DELETE AS
BEGIN
    SET NOCOUNT ON;
    IF EXISTS (SELECT 1 FROM (SELECT [IdCalculo] FROM inserted UNION SELECT [IdCalculo] FROM deleted) x
        JOIN [dbo].[movdDispCalculo] c ON c.[IdCalculo] = x.[IdCalculo] WHERE c.[Estado] <> 'EN_PROCESO')
        THROW 52111, 'Solo un cálculo EN_PROCESO admite cambios en sus nodos.', 1;
END
GO
CREATE TRIGGER [dbo].[TR_movdDispCalculoDia_Inmutable] ON [dbo].[movdDispCalculoDia] AFTER INSERT, UPDATE, DELETE AS
BEGIN
    SET NOCOUNT ON;
    IF EXISTS (SELECT 1 FROM (SELECT [IdCalculo] FROM inserted UNION SELECT [IdCalculo] FROM deleted) x
        JOIN [dbo].[movdDispCalculo] c ON c.[IdCalculo] = x.[IdCalculo] WHERE c.[Estado] <> 'EN_PROCESO')
        THROW 52112, 'Solo un cálculo EN_PROCESO admite cambios en sus días.', 1;
END
GO
CREATE TRIGGER [dbo].[TR_movdDispCalculoResumen_Inmutable] ON [dbo].[movdDispCalculoResumen] AFTER INSERT, UPDATE, DELETE AS
BEGIN
    SET NOCOUNT ON;
    IF EXISTS (SELECT 1 FROM (SELECT [IdCalculo] FROM inserted UNION SELECT [IdCalculo] FROM deleted) x
        JOIN [dbo].[movdDispCalculo] c ON c.[IdCalculo] = x.[IdCalculo] WHERE c.[Estado] <> 'EN_PROCESO')
        THROW 52113, 'Solo un cálculo EN_PROCESO admite cambios en sus resúmenes.', 1;
END
GO
