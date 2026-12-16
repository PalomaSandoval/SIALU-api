# SIALU-api: estructura por módulos

El código propio de SIALU vive en `app/Modulos/`, agrupado por función. Cada módulo reúne sus controladores,
servicios, repositorios, validaciones (`*Request`), modelos y comandos de consola.

Laravel conserva sus carpetas: `public/`, `bootstrap/`, `routes/`, `config/`, `database/`, `resources/`,
`storage/`. En `app/` solo quedan fuera de `Modulos/` las dos clases de andamiaje del framework:
`app/Http/Controllers/Controller.php` (base de los controladores) y `app/Providers/AppServiceProvider.php`.

## Árbol

```
app/Modulos/
  Compartido/                 Utilidades que usan varios módulos
    BaseDatos.php               Ejecuta procedimientos de SQL Server (sqlsrv)
    Bitacora.php                Canales de log de SIALU (application, security, audit…)
    Configuracion.php
    EncabezadosSeguridad.php    Middleware global de cabeceras HTTP
    Comandos/                   sialu:check
  Autenticacion/              Inicio y cierre de sesión, LDAP, autorización por rol y permiso
    AutenticacionController.php, InicioSesionRequest.php, AutenticacionService.php,
    AutorizacionService.php, AutorizacionRepository.php, SesionRepository.php, UsuarioRepository.php,
    GestorSesion.php, LdapService.php, DirectorioLdap.php (interfaz), AutenticacionException.php,
    ManejadorSesionArchivo.php
    Middleware/                 sialu.auth, sialu.role, sialu.permission, sialu.read
    Modelos/                    UsuarioAplicacion, UsuarioAutenticado, SesionBaseDatos, EstadoSesion, RolUsuario
  Catalogos/
    Circuitos/                  /catalogos/circuitos-bestel (CircuitosController, NodosCircuitosService)
    Usuarios/                   Tipos de usuario, permisos, asignaciones y consulta LDAP de usuarios
      Modelos/
    Fuentes/                    /catalogos/fuentes y /fuentes-navegacion
    Ubicaciones/                /catalogos/ubicaciones y /catalogos/campus
    Referencias/                Catálogos de referencia genéricos (config/reference_catalogs.php)
    Activos/                    /catalogos/asignaciones-ip y /catalogos/identificadores-activo
    EquivalenciasAcciones/      /catalogos/equivalencias-acciones y registro de acciones nuevas en la ingesta
  Monitoreo/
    Disponibilidad/             Nodos Orion, reporte de caídas y cálculo por área
      Comandos/                   sialu:orion-report
      ReporteMensual/             /monitoreo/disponibilidad/reporte-mensual (cálculo, PDF, gráficas)
        Comandos/                   sialu:orion-monthly-capture
    Amenazas/                   /monitoreo/amenazas/* (severidad de amenazas de Palo Alto)
  Consultas/
    Eventos/                    /consultas/eventos
  Integraciones/
    Ingesta/                    Infraestructura común: cursores, intentos, área de preparación, identidad de fuente
      Comandos/                   sialu:sync, sialu:integrations-check
    Orion/                      Cliente SWIS, analizadores, repositorios de eventos, alertas y estado de nodos
      Comandos/                   sialu:orion-status, -alerts, -replay, -locations, -asset-metadata, -event-messages
    PaloAlto/                   Cliente API, analizador y repositorio de eventos
    Cobertura/                  /integraciones/{adapter}/estado y /cobertura
  CorreosCircuitos/           Avisos de caída y recuperación de circuitos por correo
    Imap/, Mime/
    Comandos/                   sialu:circuit-mail:check, notify, inbox, retry, status
```

Los módulos `Compartido`, `Catalogos/Ubicaciones`, `Catalogos/Referencias`, `Catalogos/Activos`,
`Catalogos/EquivalenciasAcciones`, `Integraciones/Ingesta`, `Integraciones/Cobertura` y `CorreosCircuitos` no
estaban en el árbol propuesto. Se crearon porque esas funciones existían y no encajaban en ningún otro módulo.
`Catalogos/Circuitos` no tiene `CircuitosService`, `CircuitosRepository` ni `CircuitosRequest` porque esa
lógica ya estaba dentro del controlador. Separarla sería un cambio de comportamiento, no una reorganización,
así que no se crearon archivos vacíos.

## Convenciones

- **Namespace = ruta** (PSR-4): `app/Modulos/Catalogos/Circuitos/CircuitosController.php` declara
  `App\Modulos\Catalogos\Circuitos\CircuitosController`.
- **Nombres en español**, con el sufijo de Laravel cuando aplica: `…Controller`, `…Service`, `…Repository`,
  `…Request`, `…Command`. Los nombres propios se conservan (Orion, Palo Alto, LDAP, IMAP, MIME).
- **Comandos**: cada módulo guarda los suyos en su carpeta `Comandos/`. Laravel solo descubre por sí mismo
  `app/Console/Commands`, así que **cada carpeta `Comandos/` debe estar listada en `withCommands()` de
  `bootstrap/app.php`**. Un comando en una carpeta no listada no aparece en `php artisan list` ni lo ejecuta el
  programador.
- Las clases auxiliares de un módulo (por ejemplo `Modelos/`, `Middleware/`, `Imap/`) van en subcarpetas.
  Si algo lo usan varios módulos, va en `Compartido/`.

## Qué no cambió (contratos externos)

- Rutas HTTP (URI, métodos, nombres y middleware) y respuestas JSON.
- Nombres, argumentos y opciones de los comandos `sialu:*`, y las tareas del programador (`routes/console.php`).
- Variables de entorno y archivos de `config/`.
- Tablas, columnas y procedimientos SQL, migraciones y scripts de `scripts/` (solo se actualizaron las clases
  que citan).
- Alias de middleware (`sialu.auth`, `sialu.role`, `sialu.permission`, `sialu.read`) y enlaces del contenedor.

Las sesiones guardan solo arreglos, no objetos serializados, así que renombrar clases no invalida las sesiones
abiertas. Lo único observable que cambia es el nombre de clase en algunos mensajes técnicos: el campo
`exception` de las bitácoras y el `Tipo: …` que imprimen algunos comandos al fallar (por ejemplo
`ExcepcionImap` en lugar de `ImapException`).

## Equivalencias de archivos

Todos los movimientos se hicieron con `git mv` cuando el archivo estaba rastreado, así que `git log --follow`
conserva su historia. Los de `CorreosCircuitos` aún no estaban en Git y se movieron sin más.
<!-- La tabla siguiente se generó a partir del mapa usado para mover las clases. -->

### Compartido

| Antes | Ahora |
|---|---|
| `app/Support/Config.php` | `app/Modulos/Compartido/Configuracion.php` |
| `app/Support/Database.php` | `app/Modulos/Compartido/BaseDatos.php` |
| `app/Support/Logger.php` | `app/Modulos/Compartido/Bitacora.php` |
| `app/Http/Middleware/SecurityHeaders.php` | `app/Modulos/Compartido/EncabezadosSeguridad.php` |
| `app/Console/Commands/CheckSialuConnections.php` | `app/Modulos/Compartido/Comandos/VerificarConexionesSialuCommand.php` |

### Autenticacion

| Antes | Ahora |
|---|---|
| `app/Http/Controllers/AuthController.php` | `app/Modulos/Autenticacion/AutenticacionController.php` |
| `app/Http/Requests/LoginRequest.php` | `app/Modulos/Autenticacion/InicioSesionRequest.php` |
| `app/Services/AuthenticationService.php` | `app/Modulos/Autenticacion/AutenticacionService.php` |
| `app/Services/AuthorizationService.php` | `app/Modulos/Autenticacion/AutorizacionService.php` |
| `app/Repositories/AuthorizationRepository.php` | `app/Modulos/Autenticacion/AutorizacionRepository.php` |
| `app/Repositories/SesionRepository.php` | `app/Modulos/Autenticacion/SesionRepository.php` |
| `app/Repositories/UsuarioRepository.php` | `app/Modulos/Autenticacion/UsuarioRepository.php` |
| `app/Services/SessionManager.php` | `app/Modulos/Autenticacion/GestorSesion.php` |
| `app/Services/LdapService.php` | `app/Modulos/Autenticacion/LdapService.php` |
| `app/Contracts/LdapGateway.php` | `app/Modulos/Autenticacion/DirectorioLdap.php` |
| `app/Exceptions/AuthenticationException.php` | `app/Modulos/Autenticacion/AutenticacionException.php` |
| `app/Support/PersistentFileSessionHandler.php` | `app/Modulos/Autenticacion/ManejadorSesionArchivo.php` |
| `app/Models/ApplicationUser.php` | `app/Modulos/Autenticacion/Modelos/UsuarioAplicacion.php` |
| `app/Models/AuthenticatedUser.php` | `app/Modulos/Autenticacion/Modelos/UsuarioAutenticado.php` |
| `app/Models/DatabaseSession.php` | `app/Modulos/Autenticacion/Modelos/SesionBaseDatos.php` |
| `app/Models/SessionStatus.php` | `app/Modulos/Autenticacion/Modelos/EstadoSesion.php` |
| `app/Models/UserRole.php` | `app/Modulos/Autenticacion/Modelos/RolUsuario.php` |
| `app/Http/Middleware/AuthenticateSession.php` | `app/Modulos/Autenticacion/Middleware/AutenticarSesion.php` |
| `app/Http/Middleware/RequirePermission.php` | `app/Modulos/Autenticacion/Middleware/RequierePermiso.php` |
| `app/Http/Middleware/RequireReadAccess.php` | `app/Modulos/Autenticacion/Middleware/RequiereLectura.php` |
| `app/Http/Middleware/RequireRole.php` | `app/Modulos/Autenticacion/Middleware/RequiereRol.php` |

### Catalogos/Usuarios

| Antes | Ahora |
|---|---|
| `app/Http/Controllers/Catalogos/TipoUsuarioController.php` | `app/Modulos/Catalogos/Usuarios/TipoUsuarioController.php` |
| `app/Http/Controllers/Catalogos/PermisoController.php` | `app/Modulos/Catalogos/Usuarios/PermisoController.php` |
| `app/Http/Controllers/Catalogos/TipoUsuarioPermisoController.php` | `app/Modulos/Catalogos/Usuarios/TipoUsuarioPermisoController.php` |
| `app/Http/Controllers/UsuarioLdapController.php` | `app/Modulos/Catalogos/Usuarios/UsuarioLdapController.php` |
| `app/Services/Catalogos/TipoUsuarioService.php` | `app/Modulos/Catalogos/Usuarios/TipoUsuarioService.php` |
| `app/Services/Catalogos/PermisoService.php` | `app/Modulos/Catalogos/Usuarios/PermisoService.php` |
| `app/Services/Catalogos/TipoUsuarioPermisoService.php` | `app/Modulos/Catalogos/Usuarios/TipoUsuarioPermisoService.php` |
| `app/Services/Catalogos/WebCatalogService.php` | `app/Modulos/Catalogos/Usuarios/CatalogoWebService.php` |
| `app/Repositories/Catalogos/TipoUsuarioRepository.php` | `app/Modulos/Catalogos/Usuarios/TipoUsuarioRepository.php` |
| `app/Repositories/Catalogos/PermisoRepository.php` | `app/Modulos/Catalogos/Usuarios/PermisoRepository.php` |
| `app/Repositories/Catalogos/TipoUsuarioPermisoRepository.php` | `app/Modulos/Catalogos/Usuarios/TipoUsuarioPermisoRepository.php` |
| `app/Http/Requests/TipoUsuarioRequest.php` | `app/Modulos/Catalogos/Usuarios/TipoUsuarioRequest.php` |
| `app/Http/Requests/PermisoRequest.php` | `app/Modulos/Catalogos/Usuarios/PermisoRequest.php` |
| `app/Http/Requests/TipoUsuarioPermisoRequest.php` | `app/Modulos/Catalogos/Usuarios/TipoUsuarioPermisoRequest.php` |
| `app/Models/Catalogos/TipoUsuario.php` | `app/Modulos/Catalogos/Usuarios/Modelos/TipoUsuario.php` |
| `app/Models/Catalogos/Permiso.php` | `app/Modulos/Catalogos/Usuarios/Modelos/Permiso.php` |
| `app/Models/Catalogos/TipoUsuarioPermiso.php` | `app/Modulos/Catalogos/Usuarios/Modelos/TipoUsuarioPermiso.php` |

### Catalogos/Circuitos

| Antes | Ahora |
|---|---|
| `app/Http/Controllers/Catalogos/OrionCircuitsController.php` | `app/Modulos/Catalogos/Circuitos/CircuitosController.php` |
| `app/Services/Catalogos/OrionSwitchNames.php` | `app/Modulos/Catalogos/Circuitos/NodosCircuitosService.php` |

### Catalogos/Fuentes

| Antes | Ahora |
|---|---|
| `app/Http/Controllers/Catalogos/FuenteController.php` | `app/Modulos/Catalogos/Fuentes/FuenteController.php` |

### Catalogos/Ubicaciones, Referencias, Activos y EquivalenciasAcciones

| Antes | Ahora |
|---|---|
| `app/Http/Controllers/Catalogos/LocationsController.php` | `app/Modulos/Catalogos/Ubicaciones/UbicacionesController.php` |
| `app/Http/Controllers/Catalogos/CampusController.php` | `app/Modulos/Catalogos/Ubicaciones/CampusController.php` |
| `app/Services/Catalogos/LocationDependencies.php` | `app/Modulos/Catalogos/Ubicaciones/DependenciasUbicacion.php` |
| `app/Http/Controllers/Catalogos/ReferenceCatalogController.php` | `app/Modulos/Catalogos/Referencias/CatalogosReferenciaController.php` |
| `app/Services/Catalogos/CatalogDependencies.php` | `app/Modulos/Catalogos/Referencias/DependenciasCatalogo.php` |
| `app/Http/Controllers/Catalogos/NetworkIdentityController.php` | `app/Modulos/Catalogos/Activos/IdentidadesRedController.php` |
| `app/Http/Controllers/Catalogos/TrafficActionsController.php` | `app/Modulos/Catalogos/EquivalenciasAcciones/EquivalenciasAccionesController.php` |
| `app/Services/Catalogos/TrafficActionDiscovery.php` | `app/Modulos/Catalogos/EquivalenciasAcciones/RegistroAccionesTrafico.php` |

### Integraciones/Ingesta

| Antes | Ahora |
|---|---|
| `app/Services/Ingestion/IngestionAttempts.php` | `app/Modulos/Integraciones/Ingesta/IntentosIngesta.php` |
| `app/Services/Ingestion/IngestionCursor.php` | `app/Modulos/Integraciones/Ingesta/CursorIngesta.php` |
| `app/Services/Ingestion/IngestionDatabase.php` | `app/Modulos/Integraciones/Ingesta/BaseDatosIngesta.php` |
| `app/Services/Ingestion/SourceIdentity.php` | `app/Modulos/Integraciones/Ingesta/IdentidadFuente.php` |
| `app/Contracts/EventParserInterface.php` | `app/Modulos/Integraciones/Ingesta/AnalizadorEventos.php` |
| `app/Contracts/Repositories/StagingRepositoryInterface.php` | `app/Modulos/Integraciones/Ingesta/AreaPreparacionRepository.php` |
| `app/Repositories/FileStagingRepository.php` | `app/Modulos/Integraciones/Ingesta/AreaPreparacionArchivoRepository.php` |
| `app/Console/Commands/SyncIngestionCommand.php` | `app/Modulos/Integraciones/Ingesta/Comandos/SincronizarIngestaCommand.php` |
| `app/Console/Commands/CheckIntegrationConnections.php` | `app/Modulos/Integraciones/Ingesta/Comandos/VerificarConexionesIntegracionesCommand.php` |

### Integraciones/Orion

| Antes | Ahora |
|---|---|
| `app/Integrations/Orion/OrionClient.php` | `app/Modulos/Integraciones/Orion/ClienteOrion.php` |
| `app/Integrations/Orion/OrionPortUnavailable.php` | `app/Modulos/Integraciones/Orion/PuertoOrionNoDisponible.php` *(misma clase secundaria en el archivo de `ClienteOrion`)* |
| `app/Integrations/Orion/OrionAlertParser.php` | `app/Modulos/Integraciones/Orion/AnalizadorAlertasOrion.php` |
| `app/Integrations/Orion/OrionAlertSource.php` | `app/Modulos/Integraciones/Orion/FuenteAlertasOrion.php` |
| `app/Integrations/Orion/OrionEventSource.php` | `app/Modulos/Integraciones/Orion/FuenteEventosOrion.php` |
| `app/Integrations/Orion/OrionNodeStatusParser.php` | `app/Modulos/Integraciones/Orion/AnalizadorEstadoNodosOrion.php` |
| `app/Integrations/Orion/OrionParser.php` | `app/Modulos/Integraciones/Orion/AnalizadorEventosOrion.php` |
| `app/Repositories/SqlServerOrionAlertRepository.php` | `app/Modulos/Integraciones/Orion/AlertasOrionRepository.php` |
| `app/Repositories/SqlServerOrionAvailabilityRepository.php` | `app/Modulos/Integraciones/Orion/DisponibilidadOrionRepository.php` |
| `app/Repositories/SqlServerOrionStatusRepository.php` | `app/Modulos/Integraciones/Orion/EstadoNodosOrionRepository.php` |
| `app/Services/Catalogos/OrionAssetMetadata.php` | `app/Modulos/Integraciones/Orion/MetadatosActivosOrion.php` |
| `app/Services/Catalogos/OrionClassificationImport.php` | `app/Modulos/Integraciones/Orion/ImportacionClasificacionOrion.php` |
| `app/Console/Commands/BackfillOrionEventMessages.php` | `app/Modulos/Integraciones/Orion/Comandos/CompletarMensajesEventosOrionCommand.php` |
| `app/Console/Commands/ImportOrionAssetMetadata.php` | `app/Modulos/Integraciones/Orion/Comandos/ImportarMetadatosActivosOrionCommand.php` |
| `app/Console/Commands/ImportOrionLocations.php` | `app/Modulos/Integraciones/Orion/Comandos/ImportarUbicacionesOrionCommand.php` |
| `app/Console/Commands/ReplayOrionCommand.php` | `app/Modulos/Integraciones/Orion/Comandos/ReprocesarLoteOrionCommand.php` |
| `app/Console/Commands/SyncOrionAlertsCommand.php` | `app/Modulos/Integraciones/Orion/Comandos/SincronizarAlertasOrionCommand.php` |
| `app/Console/Commands/SyncOrionStatusCommand.php` | `app/Modulos/Integraciones/Orion/Comandos/SincronizarEstadoNodosOrionCommand.php` |

### Integraciones/PaloAlto

| Antes | Ahora |
|---|---|
| `app/Integrations/PaloAlto/PaloAltoApiSource.php` | `app/Modulos/Integraciones/PaloAlto/FuenteApiPaloAlto.php` |
| `app/Integrations/PaloAlto/PaloAltoClient.php` | `app/Modulos/Integraciones/PaloAlto/ClientePaloAlto.php` |
| `app/Integrations/PaloAlto/PaloAltoContext.php` | `app/Modulos/Integraciones/PaloAlto/ContextoPaloAlto.php` |
| `app/Integrations/PaloAlto/PaloAltoParser.php` | `app/Modulos/Integraciones/PaloAlto/AnalizadorPaloAlto.php` |
| `app/Repositories/SqlServerPaloAltoRepository.php` | `app/Modulos/Integraciones/PaloAlto/EventosPaloAltoRepository.php` |

### Integraciones/Cobertura

| Antes | Ahora |
|---|---|
| `app/Http/Controllers/IntegrationStatusController.php` | `app/Modulos/Integraciones/Cobertura/EstadoIntegracionController.php` |
| `app/Http/Controllers/IngestionCoverageController.php` | `app/Modulos/Integraciones/Cobertura/CoberturaIngestaController.php` |
| `app/Services/Coverage/HistoryStart.php` | `app/Modulos/Integraciones/Cobertura/InicioHistoria.php` |
| `app/Services/Coverage/IngestionCoverage.php` | `app/Modulos/Integraciones/Cobertura/CoberturaIngesta.php` |
| `app/Services/Coverage/IngestionFreshness.php` | `app/Modulos/Integraciones/Cobertura/VigenciaIngesta.php` |
| `app/Services/Coverage/StreamEvidence.php` | `app/Modulos/Integraciones/Cobertura/EvidenciaFlujos.php` |

### Monitoreo/Disponibilidad

| Antes | Ahora |
|---|---|
| `app/Http/Controllers/OrionNodesController.php` | `app/Modulos/Monitoreo/Disponibilidad/NodosOrionController.php` |
| `app/Services/Availability/AreaAvailabilityCalculator.php` | `app/Modulos/Monitoreo/Disponibilidad/CalculadoraDisponibilidadArea.php` |
| `app/Services/Availability/OrionAvailabilityReport.php` | `app/Modulos/Monitoreo/Disponibilidad/ReporteDisponibilidadOrion.php` |
| `app/Console/Commands/OrionReportCommand.php` | `app/Modulos/Monitoreo/Disponibilidad/Comandos/ReporteOrionCommand.php` |
| `app/Http/Controllers/MonthlyAvailabilityController.php` | `app/Modulos/Monitoreo/Disponibilidad/ReporteMensual/ReporteMensualController.php` |
| `app/Services/Availability/Monthly/MonthlyReportService.php` | `app/Modulos/Monitoreo/Disponibilidad/ReporteMensual/ReporteMensualService.php` |
| `app/Services/Availability/Monthly/MonthlyCalculationRepository.php` | `app/Modulos/Monitoreo/Disponibilidad/ReporteMensual/CalculoMensualRepository.php` |
| `app/Services/Availability/Monthly/MonthlyCalculationRunner.php` | `app/Modulos/Monitoreo/Disponibilidad/ReporteMensual/EjecutorCalculoMensual.php` |
| `app/Services/Availability/Monthly/MonthlyPeriod.php` | `app/Modulos/Monitoreo/Disponibilidad/ReporteMensual/PeriodoMensual.php` |
| `app/Services/Availability/Monthly/MonthlyReportBuilder.php` | `app/Modulos/Monitoreo/Disponibilidad/ReporteMensual/ConstructorReporteMensual.php` |
| `app/Services/Availability/Monthly/MonthlyReportCharts.php` | `app/Modulos/Monitoreo/Disponibilidad/ReporteMensual/GraficasReporteMensual.php` |
| `app/Services/Availability/Monthly/MonthlyReportPdf.php` | `app/Modulos/Monitoreo/Disponibilidad/ReporteMensual/PdfReporteMensual.php` |
| `app/Services/Availability/Monthly/MonthlyReportScope.php` | `app/Modulos/Monitoreo/Disponibilidad/ReporteMensual/AlcanceReporteMensual.php` |
| `app/Services/Availability/Monthly/MonthlyReportTemplate.php` | `app/Modulos/Monitoreo/Disponibilidad/ReporteMensual/PlantillaReporteMensual.php` |
| `app/Console/Commands/OrionMonthlyCaptureCommand.php` | `app/Modulos/Monitoreo/Disponibilidad/ReporteMensual/Comandos/CapturaMensualOrionCommand.php` |

### Monitoreo/Amenazas

| Antes | Ahora |
|---|---|
| `app/Http/Controllers/ThreatSeverityController.php` | `app/Modulos/Monitoreo/Amenazas/SeveridadAmenazasController.php` |
| `app/Services/ThreatSeverity.php` | `app/Modulos/Monitoreo/Amenazas/SeveridadAmenazas.php` |

### Consultas/Eventos

| Antes | Ahora |
|---|---|
| `app/Http/Controllers/EventQueriesController.php` | `app/Modulos/Consultas/Eventos/ConsultaEventosController.php` |
| `app/Services/Catalogos/NetworkZoneDiscovery.php` | `app/Modulos/Consultas/Eventos/DescubrimientoZonasRed.php` |

### CorreosCircuitos

| Antes | Ahora |
|---|---|
| `app/Services/CircuitMail/CircuitMailConfig.php` | `app/Modulos/CorreosCircuitos/ConfiguracionCorreos.php` |
| `app/Services/CircuitMail/CircuitMailHtmlRenderer.php` | `app/Modulos/CorreosCircuitos/RenderizadorHtmlAvisos.php` |
| `app/Services/CircuitMail/InboxProcessor.php` | `app/Modulos/CorreosCircuitos/ProcesadorBuzon.php` |
| `app/Services/CircuitMail/IncidentDetector.php` | `app/Modulos/CorreosCircuitos/DetectorIncidentes.php` |
| `app/Services/CircuitMail/MessageAssociator.php` | `app/Modulos/CorreosCircuitos/AsociadorMensajes.php` |
| `app/Services/CircuitMail/MessageComposer.php` | `app/Modulos/CorreosCircuitos/CompositorMensajes.php` |
| `app/Services/CircuitMail/OutboundMailer.php` | `app/Modulos/CorreosCircuitos/EnvioAvisos.php` |
| `app/Services/CircuitMail/Redactor.php` | `app/Modulos/CorreosCircuitos/OcultadorCredenciales.php` |
| `app/Services/CircuitMail/SentMessageLocator.php` | `app/Modulos/CorreosCircuitos/LocalizadorEnviados.php` |
| `app/Services/CircuitMail/Imap/ImapClient.php` | `app/Modulos/CorreosCircuitos/Imap/ClienteImap.php` |
| `app/Services/CircuitMail/Imap/ImapConnector.php` | `app/Modulos/CorreosCircuitos/Imap/ConectorImap.php` |
| `app/Services/CircuitMail/Imap/ImapException.php` | `app/Modulos/CorreosCircuitos/Imap/ExcepcionImap.php` |
| `app/Services/CircuitMail/Imap/ImapStream.php` | `app/Modulos/CorreosCircuitos/Imap/CanalImap.php` |
| `app/Services/CircuitMail/Imap/SocketImapStream.php` | `app/Modulos/CorreosCircuitos/Imap/CanalImapSocket.php` |
| `app/Services/CircuitMail/Mime/MimeMessageParser.php` | `app/Modulos/CorreosCircuitos/Mime/AnalizadorMensajeMime.php` |
| `app/Console/Commands/CircuitMail/CircuitMailCheckCommand.php` | `app/Modulos/CorreosCircuitos/Comandos/VerificarCorreosCircuitosCommand.php` |
| `app/Console/Commands/CircuitMail/CircuitMailInboxCommand.php` | `app/Modulos/CorreosCircuitos/Comandos/BuzonCorreosCircuitosCommand.php` |
| `app/Console/Commands/CircuitMail/CircuitMailNotifyCommand.php` | `app/Modulos/CorreosCircuitos/Comandos/NotificarCorreosCircuitosCommand.php` |
| `app/Console/Commands/CircuitMail/CircuitMailRetryCommand.php` | `app/Modulos/CorreosCircuitos/Comandos/ReintentarCorreoCircuitoCommand.php` |
| `app/Console/Commands/CircuitMail/CircuitMailStatusCommand.php` | `app/Modulos/CorreosCircuitos/Comandos/EstadoCorreosCircuitosCommand.php` |
